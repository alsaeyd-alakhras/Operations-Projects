<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordLanding;
use App\Services\RecordStatistics;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** الصفحة الرئيسية وإحصائيات يافا (خطة 2.4). */
class StatisticsTest extends TestCase
{
    use DatabaseTransactions;

    private const VIEWER = ['records.view', 'records.statistics'];

    private const SECTIONS = ['monthly', 'branches', 'sources', 'organisations', 'doctors', 'operations', 'consent', 'money'];

    private function viewer(array $extra = [], array $attributes = []): User
    {
        return $this->makeUser(array_merge(self::VIEWER, $extra), $attributes);
    }

    private function statistics(User $user, array $query = []): TestResponse
    {
        return $this->actingAs($user)->getJson(route('dashboard.statistics', $query));
    }

    private function record(array $attributes = []): Record
    {
        return $this->makeRecord($attributes + ['date' => '2026-03-10']);
    }

    private function branch(string $name = 'فرع الاختبار'): Branch
    {
        return Branch::create(['name' => $name]);
    }

    /** سجل في كل حالة من حالات المسار. */
    private function seedWorkflow(Branch $branch): void
    {
        // جديد: بانتظار المكتب (2)، بلا فرع (1)
        $this->record(['branch_id' => $branch->id]);
        $this->record(['branch_id' => $branch->id, 'management_status' => 'pending']);
        $this->record();
        // الترشيح: بانتظار الإدارة (2)، موافق (3)
        $this->record(['branch_id' => $branch->id, 'eligible' => true]);
        $this->record(['branch_id' => $branch->id, 'eligible' => true, 'management_status' => 'pending']);
        foreach (range(1, 3) as $i) {
            $this->record(['branch_id' => $branch->id, 'eligible' => true, 'management_status' => 'approved']);
        }
        // تم التنفيذ (2)، الرفض (2)، الأرشيف (1)
        $this->record(['done' => true]);
        $this->record(['done' => true, 'branch_id' => $branch->id, 'management_status' => 'approved']);
        $this->record(['branch_id' => $branch->id, 'eligible' => false]);
        $this->record(['branch_id' => $branch->id, 'eligible' => true, 'management_status' => 'rejected']);
        $this->record(['archived' => 1, 'done' => true]);
    }

    // ===== الصفحة الرئيسية =====

    public function test_statistics_holder_stays_on_home_with_buttons_and_statistics(): void
    {
        $user = $this->viewer();
        $response = $this->actingAs($user)->get(route('dashboard'))->assertOk();

        $response->assertSee('id="statistics"', false)
            ->assertSee('class="home-card" href="'.RecordLanding::url($user).'"', false)
            ->assertSee('js/home-statistics.js', false)
            ->assertDontSee('href="'.route('kuwaiti-cases.index').'"', false)
            // بلا صلاحية مالية أو أرشيف: لا بطاقة مبالغ ولا رابط أرشيف
            ->assertDontSee('data-card="money"', false)
            ->assertDontSee('data-stage="archived"', false);
    }

    public function test_single_section_users_without_statistics_are_still_redirected(): void
    {
        $yafa = $this->makeUser(['records.view']);
        $this->actingAs($yafa)->get(route('dashboard'))->assertRedirect(RecordLanding::url($yafa));

        $this->actingAs($this->makeUser(['kuwaiticases.view']))->get(route('dashboard'))
            ->assertRedirect(route('kuwaiti-cases.index'));
    }

    public function test_two_section_user_without_statistics_sees_the_picker_only(): void
    {
        $this->actingAs($this->makeUser(['records.view', 'kuwaiticases.view']))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('home-grid', false)
            ->assertDontSee('id="statistics"', false)
            ->assertDontSee('home-statistics.js', false);
    }

    public function test_branch_users_never_get_statistics(): void
    {
        $branch = $this->branch();
        $yafaOnly = $this->viewer([], ['branch_id' => $branch->id]);
        $this->actingAs($yafaOnly)->get(route('dashboard'))->assertRedirect(RecordLanding::url($yafaOnly));
        $this->statistics($yafaOnly)->assertForbidden();

        $both = $this->viewer(['kuwaiticases.view'], ['branch_id' => $branch->id]);
        $this->actingAs($both)->get(route('dashboard'))->assertOk()->assertDontSee('id="statistics"', false);
        $this->statistics($both)->assertForbidden();
    }

    public function test_statistics_need_the_ability_and_yafa_view(): void
    {
        $this->statistics($this->makeUser(['records.view']))->assertForbidden();
        $this->statistics($this->makeUser(['records.statistics']))->assertForbidden();

        // معه «الإحصائيات» دون عرض يافا: رئيسية بزر الكويتي بلا إحصائيات
        $kuwaiti = $this->makeUser(['records.statistics', 'kuwaiticases.view']);
        $this->actingAs($kuwaiti)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('href="'.route('kuwaiti-cases.index').'"', false)
            ->assertDontSee('id="statistics"', false);
    }

    public function test_guests_cannot_read_statistics(): void
    {
        $this->getJson(route('dashboard.statistics'))->assertUnauthorized();
    }

    public function test_super_admin_gets_every_section(): void
    {
        $admin = $this->makeSuperAdmin();
        $response = $this->actingAs($admin)->get(route('dashboard'))->assertOk();
        foreach (self::SECTIONS as $section) {
            $response->assertSee('data-card="'.$section.'"', false);
        }
        $response->assertSee('data-stage="archived"', false);

        $json = $this->statistics($admin)->assertOk()->json();
        foreach (self::SECTIONS as $section) {
            $this->assertNotNull($json[$section], $section);
        }
    }

    // ===== الأعداد =====

    public function test_stage_and_pending_counts_match_the_stage_pages(): void
    {
        $this->seedWorkflow($this->branch());
        $user = $this->viewer(['records.archive']);

        $json = $this->statistics($user)->assertOk()->json();

        $this->assertSame(['new' => 3, 'nomination' => 5, 'done' => 2, 'completed' => 0, 'rejected' => 2, 'archived' => 1], $json['stages']);
        $this->assertSame(13, $json['total']);
        foreach (array_keys(Record::STAGES) as $stage) {
            $this->assertSame(Record::query()->stage($stage)->count(), $json['stages'][$stage], $stage);
        }
        $this->assertSame(['office' => 2, 'management' => 2, 'approved' => 3, 'no_branch' => 1], $json['pending']);
        $this->assertSame($json['stages']['new'], $json['pending']['office'] + $json['pending']['no_branch']);
        $this->assertSame($json['stages']['nomination'], $json['pending']['management'] + $json['pending']['approved']);
    }

    public function test_archive_is_counted_only_for_archive_page_holders(): void
    {
        $this->record();
        $this->record(['archived' => 1, 'doctor' => 'طبيب الأرشيف', 'date' => '2019-01-01']);

        $json = $this->statistics($this->viewer())->assertOk()->json();
        $this->assertFalse($json['includes_archive']);
        $this->assertArrayNotHasKey('archived', $json['stages']);
        $this->assertSame(1, $json['total']);
        $this->assertSame(1, $json['doctors']['total']);
        $this->assertStringNotContainsString('طبيب الأرشيف', json_encode($json['doctors'], JSON_UNESCAPED_UNICODE));
        $this->assertSame(['2026-03'], array_column($json['monthly'], 'month'));

        $json = $this->statistics($this->viewer(['records.archive']))->assertOk()->json();
        $this->assertTrue($json['includes_archive']);
        $this->assertSame(1, $json['stages']['archived']);
        $this->assertSame(2, $json['total']);
    }

    public function test_year_period_and_new_only_filters(): void
    {
        $this->record(['date' => '2025-05-01']);
        $this->record(['date' => '2026-01-15']);
        $this->record(['date' => '2026-02-20', 'nomination_source' => null]);
        $this->record(['date' => '2026-02-21', 'nomination_source' => '']);
        $user = $this->viewer();

        $total = fn (array $query) => $this->statistics($user, $query)->assertOk()->json('total');

        $this->assertSame(4, $total([]));
        $this->assertSame(4, $total(['year' => 'all']));
        $this->assertSame(3, $total(['year' => 2026]));
        $this->assertSame(2, $total(['from_date' => '2026-01-15', 'to_date' => '2026-02-20']));
        $this->assertSame(3, $total(['from_date' => '2026-01-15']));
        $this->assertSame(1, $total(['to_date' => '2025-05-01']));
        $this->assertSame(2, $total(['new_only' => 1]));
        $this->assertSame(4, $total(['new_only' => 0]));
        $this->assertSame(1, $total(['new_only' => 1, 'year' => 2026]));

        $filtered = $this->statistics($user, ['year' => 2026, 'new_only' => 1])->json();
        $this->assertSame(1, array_sum(array_column($filtered['monthly'], 'total')));
        $this->assertSame(1, $filtered['operations']['total']);
        $this->assertSame(1, $filtered['consent']['all']['total']);

        $this->statistics($user, ['from_date' => '2026-02-01', 'to_date' => '2026-01-01'])->assertStatus(422);
        $this->statistics($user, ['from_date' => 'abc'])->assertStatus(422);
        $this->statistics($user, ['year' => "2026' OR 1=1"])->assertStatus(422);
        $this->actingAs($user)->get(route('dashboard'))->assertSee('<option value="2025">', false);
    }

    public function test_monthly_movement_fills_empty_months(): void
    {
        $this->record(['date' => '2025-11-05', 'done' => true]);
        $this->record(['date' => '2025-11-25']);
        $this->record(['date' => '2026-02-01']);

        $this->assertSame([
            ['month' => '2025-11', 'total' => 2, 'done' => 1],
            ['month' => '2025-12', 'total' => 0, 'done' => 0],
            ['month' => '2026-01', 'total' => 0, 'done' => 0],
            ['month' => '2026-02', 'total' => 1, 'done' => 0],
        ], $this->statistics($this->viewer())->assertOk()->json('monthly'));
    }

    public function test_a_mistyped_date_does_not_generate_thousands_of_months(): void
    {
        $this->record(['date' => '1026-02-01']);
        $this->record(['date' => '2026-02-01']);

        $this->assertCount(2, $this->statistics($this->viewer())->assertOk()->json('monthly'));
    }

    public function test_empty_database_returns_zeros(): void
    {
        $json = $this->statistics($this->viewer(['records.financial']))->assertOk()->json();

        $this->assertSame(0, $json['total']);
        $this->assertSame([], $json['monthly']);
        $this->assertSame([], $json['doctors']['rows']);
        $this->assertSame(0, $json['consent']['all']['total']);
        $this->assertSame(0, $json['money']['totals']['amount']);
    }

    // ===== التوزيعات =====

    public function test_branches_include_empty_ones_and_unassigned_last(): void
    {
        $busy = $this->branch('فرع أ');
        $idle = $this->branch('فرع ب');
        $this->record(['branch_id' => $busy->id]);
        $this->record(['branch_id' => $busy->id, 'eligible' => false]);
        $this->record();
        $this->record();
        $this->record();

        $rows = collect($this->statistics($this->viewer())->assertOk()->json('branches'));

        $this->assertNull($rows->last()['id']);
        $this->assertSame(3, $rows->last()['total']);
        $busyRow = $rows->firstWhere('id', $busy->id);
        $this->assertSame(['new' => 1, 'nomination' => 0, 'done' => 0, 'completed' => 0, 'rejected' => 1], $busyRow['counts']);
        $this->assertSame(0, $rows->firstWhere('id', $idle->id)['total']);
        $this->assertSame(5, $rows->sum('total'));
    }

    public function test_merged_doctor_spellings_are_grouped_without_changing_records(): void
    {
        Doctor::create(['name' => 'عوض أبو حسان', 'aliases' => ['عوض حسان', 'عوص حسان']]);
        $records = collect(['عوض أبو حسان', 'عوض ابو حسان', 'د. عوض حسان', 'عوض  حسان', 'عوص حسان'])
            ->map(fn (string $name) => $this->record(['doctor' => $name]));
        // طبيب غير مضاف للقائمة: تُجمع صيغتاه وتظهر الأكثر استعمالاً
        $this->record(['doctor' => 'أحمد المجهول']);
        $this->record(['doctor' => 'أحمد المجهول']);
        $this->record(['doctor' => 'د احمد المجهول']);
        $this->record(['doctor' => null]);
        $this->record(['doctor' => '  ']);

        $doctors = $this->statistics($this->viewer())->assertOk()->json('doctors');

        $this->assertSame([['label' => 'عوض أبو حسان', 'count' => 5], ['label' => 'أحمد المجهول', 'count' => 3]], $doctors['rows']);
        $this->assertSame(2, $doctors['groups']);
        $this->assertSame(2, $doctors['blank']);
        $this->assertSame(10, $doctors['total']);
        $this->assertSame('د. عوض حسان', $this->freshRecord($records[2])->doctor);
    }

    public function test_operations_group_close_spellings_and_cap_the_list(): void
    {
        $this->record(['operation' => 'إزالة المياه البيضاء']);
        $this->record(['operation' => 'ازاله المياه  البيضاء']);
        $this->record(['operation' => 'ازاله المياه  البيضاء']);
        foreach (range(1, RecordStatistics::MAX_ROWS + 4) as $i) {
            $this->record(['operation' => 'عملية '.$i]);
        }

        $operations = $this->statistics($this->viewer())->assertOk()->json('operations');

        $this->assertSame(['label' => 'ازاله المياه البيضاء', 'count' => 3], $operations['rows'][0]);
        $this->assertCount(RecordStatistics::MAX_ROWS, $operations['rows']);
        $this->assertSame(RecordStatistics::MAX_ROWS + 5, $operations['groups']);
        $this->assertSame(5, $operations['other']);
        $this->assertSame(RecordStatistics::MAX_ROWS + 7, $operations['total']);
        $this->assertSame($operations['total'], array_sum(array_column($operations['rows'], 'count')) + $operations['other'] + $operations['blank']);
    }

    public function test_sources_and_organisations(): void
    {
        Financier::create(['financier_number' => '900', 'name' => 'مؤسسة الأمل']);
        // رقم مكرر في الممولين لا يضاعف العدد
        Financier::create(['financier_number' => '900', 'name' => 'مؤسسة مكررة']);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => '900']);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => '900']);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => '901']);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => null]);
        $this->record(['financier_number' => '900']);
        $this->record(['nomination_source' => null, 'financier_number' => '900']);

        $json = $this->statistics($this->viewer())->assertOk()->json();

        $this->assertSame(
            ['yafa_secretariat' => 1, 'institution' => 4, 'legacy' => 1],
            array_column($json['sources'], 'count', 'key')
        );
        $this->assertSame(
            ['مؤسسة الأمل' => 2, 'بلا رقم ممول' => 1, 'رقم 901 (غير موجود في الممولين)' => 1],
            array_column($json['organisations']['rows'], 'count', 'label')
        );
        $this->assertSame(4, $json['organisations']['total']);
    }

    public function test_consent_uploaded_and_missing(): void
    {
        $uploaded = $this->record(['done' => true]);
        $uploaded->forceFill(['consent_path' => 'consents/a.pdf'])->saveQuietly();
        $open = $this->record();
        $open->forceFill(['consent_path' => 'consents/b.pdf'])->saveQuietly();
        $this->record(['done' => true]);
        $this->record();
        $this->record();

        $response = $this->statistics($this->viewer())->assertOk();

        $this->assertSame([
            'all' => ['total' => 5, 'uploaded' => 2, 'missing' => 3],
            'done' => ['total' => 2, 'uploaded' => 1, 'missing' => 1],
        ], $response->json('consent'));
        $this->assertStringNotContainsString('consents/', $response->getContent());
    }

    // ===== الصلاحيات وقيود الأعمدة =====

    public function test_money_totals_need_the_financial_ability(): void
    {
        config(['records.show_private' => true]);
        $this->record(['amount' => 100, 'doctor_share' => 40, 'anesthesiologists_share' => 10, 'bed' => 5, 'private' => 1]);
        $this->record(['amount' => 200, 'doctor_share' => null, 'anesthesiologists_share' => 0, 'bed' => 0, 'private' => 0, 'done' => true]);

        $this->assertNull($this->statistics($this->viewer())->assertOk()->json('money'));

        $money = $this->statistics($this->viewer(['records.financial']))->assertOk()->json('money');
        $this->assertSame(['amount' => 300, 'doctor_share' => 40, 'anesthesiologists_share' => 10, 'bed' => 5, 'private' => 1], $money['totals']);
        $stages = array_column($money['stages'], 'values', 'key');
        $this->assertSame(100, $stages['new']['amount']);
        $this->assertSame(200, $stages['done']['amount']);
        $this->assertArrayNotHasKey('archived', $stages);
    }

    public function test_hidden_columns_get_no_breakdowns_and_no_filters(): void
    {
        $profile = ColumnProfile::create(['name' => 'إحصاء مقيد '.uniqid(), 'columns' => ['operation'], 'restricted' => true]);
        $user = $this->viewer(['records.financial'], ['column_profile_id' => $profile->id]);
        $this->record(['date' => '2025-01-01', 'doctor' => 'طبيب محجوب', 'nomination_source' => null]);
        $this->record(['date' => '2026-01-01']);

        $response = $this->statistics($user, ['from_date' => '2026-01-01', 'new_only' => 1])->assertOk();
        $json = $response->json();

        foreach (array_diff(self::SECTIONS, ['operations']) as $section) {
            $this->assertNull($json[$section], $section);
        }
        $this->assertNotNull($json['operations']);
        $this->assertSame([], $json['pending']);
        // الفلتر على عمود محجوب يُتجاهل
        $this->assertSame(2, $json['total']);
        $this->assertStringNotContainsString('طبيب محجوب', $response->getContent());

        $this->actingAs($user)->get(route('dashboard'))->assertOk()
            ->assertSee('data-card="operations"', false)
            ->assertDontSee('data-card="doctors"', false)
            ->assertDontSee('data-card="money"', false)
            ->assertDontSee('data-pending=', false)
            ->assertDontSee('name="from_date"', false)
            ->assertDontSee('name="new_only"', false);
    }

    public function test_restricted_profile_limits_money_columns_and_dependent_values(): void
    {
        $profile = ColumnProfile::create([
            'name' => 'إحصاء مالي '.uniqid(),
            'columns' => ['amount', 'nomination_source', 'financier', 'date'],
            'restricted' => true,
        ]);
        $user = $this->viewer(['records.financial'], ['column_profile_id' => $profile->id]);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => '55501', 'done' => true]);
        $this->record(['nomination_source' => Record::SOURCE_INSTITUTION, 'financier_number' => '55502']);

        $response = $this->statistics($user)->assertOk();

        $this->assertSame(['amount'], array_column($response->json('money.fields'), 'key'));
        $this->assertSame(['amount'], array_keys($response->json('money.totals')));
        // عمود «تمت» محجوب: الحركة الشهرية بلا تفصيل المنفذ
        $this->assertNull($response->json('monthly.0.done'));
        // رقم الممول محجوب: لا يظهر ضمن أسماء المؤسسات
        $this->assertSame([['label' => 'ممول غير معرّف', 'count' => 2]], $response->json('organisations.rows'));
        $this->assertStringNotContainsString('5550', $response->getContent());
    }
}
