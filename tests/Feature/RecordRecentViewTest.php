<?php

namespace Tests\Feature;

use App\Exports\RecordsExport;
use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

/** العرض الافتراضي (من سنة config فما بعد)، ترتيب التبويبات، البحث السريع، وتغيير الممول من الجدول. */
class RecordRecentViewTest extends TestCase
{
    use DatabaseTransactions;

    private const MARK = 'عرض-حديث';

    protected function setUp(): void
    {
        parent::setUp();
        config(['records.default_from_year' => 2026]);
    }

    public function test_default_view_hides_only_records_dated_before_the_starting_year(): void
    {
        $this->records();
        $user = $this->makeSuperAdmin();

        $this->assertSame(['2026-01-01', '2027-05-05'], $this->dates($user, ['year' => 'recent']));
        $this->assertSame(['2025-12-31', '2026-01-01', '2027-05-05'], $this->dates($user, ['year' => 'all']));
        $this->assertSame(['2025-12-31'], $this->dates($user, ['year' => 2025]));

        config(['records.default_from_year' => 0]);
        $this->assertCount(3, $this->dates($user, ['year' => 'recent']));
    }

    public function test_a_record_without_a_date_stays_visible(): void
    {
        // العمود NOT NULL، فـ«بلا تاريخ» تاريخ صفري كما قد يدخل من phpMyAdmin
        $record = $this->makeRecord(['name' => self::MARK.' بلا تاريخ']);
        $mode = DB::selectOne('select @@session.sql_mode as mode')->mode;
        DB::statement("set session sql_mode = ''");
        DB::table('records')->where('id', $record->id)->update(['date' => '0000-00-00']);
        DB::statement('set session sql_mode = ?', [$mode]);

        $this->assertTrue(Record::query()->recent()->whereKey($record->id)->exists());
        $this->assertSame([$record->id], array_column($this->table($this->makeSuperAdmin(), ['focus' => $record->id])['data'], 'edit'));
        $this->assertContains($record->id, Record::query()->recent()->pluck('id')->all());
    }

    public function test_every_deliberate_look_includes_older_records(): void
    {
        [$old] = $this->records();
        $user = $this->makeSuperAdmin();
        $all = ['2025-12-31', '2026-01-01', '2027-05-05'];

        $this->assertSame($all, $this->dates($user, ['q' => self::MARK]));
        $this->assertSame($all, $this->dates($user, ['filters' => ['name' => ['contains' => self::MARK]]]));
        $this->assertSame($all, $this->dates($user, ['filters' => ['operation' => ['values' => [self::MARK.' عملية']]]]));
        $this->assertSame($all, $this->dates($user, ['from_date' => '2000-01-01']));
        $this->assertSame($all, $this->dates($user, ['from_age' => 1]));
        $this->assertSame(['2025-12-31'], $this->dates($user, ['focus' => $old->id]));

        // فلتر لا يطبق شيئاً ليس بحثاً
        $this->assertCount(2, $this->dates($user, ['filters' => ['name' => ['values' => []], 'unknown' => ['values' => ['x']]]]));
    }

    public function test_a_filter_on_a_hidden_column_does_not_reveal_older_records(): void
    {
        $this->records();
        $profile = ColumnProfile::create(['name' => self::MARK.' مقيد', 'columns' => ['name', 'date'], 'restricted' => true]);
        $user = $this->makeUser(['records.view'], ['column_profile_id' => $profile->id]);

        $this->assertCount(2, $this->dates($user, ['filters' => ['operation' => ['values' => [self::MARK.' عملية']]], 'from_age' => 1]));
    }

    public function test_tab_counts_totals_export_and_options_match_the_table(): void
    {
        $this->records();
        $user = $this->makeSuperAdmin();
        $before = Record::stageCounts(Record::query()->recent())[Record::STAGE_NEW];

        $counts = $this->actingAs($user)->getJson(route('records.stageCounts'))->assertOk()->json('counts');
        $this->assertSame($before, $counts[Record::STAGE_NEW]);
        $this->assertSame(Record::stageCounts()[Record::STAGE_NEW] - Record::query()->stage('new')->where('date', '<', '2026-01-01')->count(), $counts[Record::STAGE_NEW]);

        $json = $this->table($user, ['year' => 'recent']);
        $this->assertSame((float) Record::query()->stage('new')->recent()->sum('amount'), (float) $json['totals']['amount']);
        $this->assertSame($counts[Record::STAGE_NEW], $json['count']);

        Excel::fake();
        $this->actingAs($user)->post(route('records.export'), ['stage' => 'new', 'year' => 'recent', 'filters' => '{}'])->assertOk();
        Excel::matchByRegex();
        Excel::assertDownloaded('/xlsx$/', function (RecordsExport $export) use ($counts) {
            return count($export->array()) === $counts[Record::STAGE_NEW];
        });

        $options = fn (array $params) => $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'phone_number2', 'stage' => 'new'] + $params))->assertOk()->json('values');
        $this->assertNotContains('0560000025', $options(['year' => 'recent']));
        $this->assertContains('0560000026', $options(['year' => 'recent']));
        $this->assertContains('0560000025', $options(['year' => 'all']));
        // الكتابة داخل قائمة الفلتر بحث
        $this->assertContains('0560000025', $options(['year' => 'recent', 'q' => '0560000025']));
    }

    public function test_year_control_tabs_order_and_quick_search_are_rendered(): void
    {
        $this->records();
        $user = $this->makeSuperAdmin();

        $html = $this->actingAs($user)->get(route('records.index'))->assertOk()->getContent();
        $this->assertStringContainsString('<option value="recent" selected>2026 وما بعد</option>', $html);
        $this->assertStringContainsString('"defaultYear":"recent"', $html);
        $this->assertStringContainsString('id="rec-quick-name"', $html);
        // الأساس المشترك يُحمّل قبل سكربتات الميزات
        $this->assertLessThan(strpos($html, 'RecordsPage.config.form'), strpos($html, 'js/records/core.js'));
        $this->assertLessThan(strpos($html, 'js/records/financier.js'), strpos($html, 'js/records/table.js'));
        $this->assertStringContainsString('<option value="'.self::MARK.' عملية">', $html);
        preg_match_all('/class="rec-tab [^"]*"[^>]*data-stage="([a-z]+)"/', $html, $tabs);
        $this->assertSame(['new', 'nomination', 'done', 'completed', 'archived', 'rejected', 'all'], $tabs[1]);

        $limited = $this->makeUser(['records.view']);
        $html = $this->actingAs($limited)->get(route('records.index'))->assertOk()->getContent();
        preg_match_all('/class="rec-tab [^"]*"[^>]*data-stage="([a-z]+)"/', $html, $tabs);
        $this->assertSame(['new', 'nomination', 'done', 'completed', 'rejected', 'all'], $tabs[1]);
        $this->assertStringNotContainsString('financier.js', $html);
    }

    public function test_orphan_is_a_valid_income_status(): void
    {
        $this->assertSame('يتيم', Record::INCOME_STATUSES['orphan']);
        $record = $this->makeRecord(['income_status' => 'orphan', 'name' => self::MARK, 'date' => '2026-02-02']);
        $user = $this->makeSuperAdmin();

        $row = $this->table($user, ['filters' => ['income_status' => ['value' => 'orphan'], 'name' => ['contains' => self::MARK]]])['data'];
        $this->assertSame([$record->id], array_column($row, 'edit'));
        $this->assertSame('يتيم', $row[0]['income_status_label']);
    }

    public function test_financier_change_button_follows_the_update_rules(): void
    {
        $this->makeRecord(['name' => self::MARK, 'date' => '2026-02-02']);
        $this->makeRecord(['name' => self::MARK.' مؤرشف', 'date' => '2026-02-03', 'archived' => 1]);
        $flags = fn (User $user, string $route = 'records.index') => array_column($this->table($user, ['q' => self::MARK], $route)['data'], 'can_financier');
        $able = ['records.view', 'records.update', 'records.financier-number'];

        $this->assertSame([true], $flags($this->makeUser($able)));
        $this->assertSame([false], $flags($this->makeUser(['records.view', 'records.update'])));
        $this->assertSame([false], $flags($this->makeUser(['records.view', 'records.financier-number'])));
        $this->assertSame([true], $flags($this->makeUser([...$able, 'records.archive']), 'records.archived'));
    }

    public function test_inline_financier_change_writes_only_the_financier_and_is_refused_without_rights(): void
    {
        Financier::create(['financier_number' => '20261234', 'name' => self::MARK.' ممول', 'type' => Financier::TYPE_ASSOCIATION]);
        $record = $this->makeRecord(['name' => self::MARK, 'date' => '2026-02-02', 'financier_number' => '7', 'nomination_source' => null]);
        $archived = $this->makeRecord(['date' => '2026-02-02', 'financier_number' => '7', 'archived' => 1]);
        $able = ['records.view', 'records.update', 'records.financier-number'];
        $put = fn (User $user, Record $target, string $number) => $this->ajaxAs($user)->put(route('records.update', $target->id), ['financier_number' => $number]);

        $put($this->makeUser(['records.view', 'records.update']), $record, '20261234')->assertOk();
        $this->assertSame('7', $this->freshRecord($record)->financier_number);
        $put($this->makeUser(['records.view', 'records.financier-number']), $record, '20261234')->assertForbidden();
        $put($this->makeUser($able), $archived, '20261234')->assertForbidden();
        $put($this->makeUser($able), $record, '99999999')->assertStatus(422);
        $this->assertSame('7', $this->freshRecord($record)->financier_number);

        $put($this->makeUser($able), $record, '20261234')->assertOk();
        $after = $this->freshRecord($record);
        $this->assertSame('20261234', $after->financier_number);
        $this->assertSame(
            collect($record->getAttributes())->except(['financier_number', 'updated_at'])->all(),
            collect($after->getAttributes())->except(['financier_number', 'updated_at'])->all(),
        );
    }

    public function test_branch_and_restricted_users_get_no_financier_button_and_cannot_change_it(): void
    {
        Financier::create(['financier_number' => '1001', 'name' => self::MARK.' ممول']);
        $branch = Branch::create(['name' => self::MARK.' فرع']);
        $record = $this->makeRecord(['name' => self::MARK, 'date' => '2026-02-02', 'financier_number' => '7', 'branch_id' => $branch->id, 'nomination_source' => null]);
        $able = ['records.view', 'records.update', 'records.financier-number'];
        $profile = ColumnProfile::create(['name' => self::MARK.' بلا رقم', 'columns' => ['name', 'date'], 'restricted' => true]);

        foreach ([['branch_id' => $branch->id], ['column_profile_id' => $profile->id]] as $attributes) {
            $user = $this->makeUser($able, $attributes);
            // المقيّد بملف أعمدة يعدّل من النافذة (AJAX)، فالطلب هنا كطلب المنتقي
            $this->assertSame([false], array_column($this->table($user, ['q' => self::MARK])['data'], 'can_financier'));
            $this->ajaxAs($user)->put(route('records.update', $record->id), ['financier_number' => '1001'])->assertOk();
            $this->assertSame('7', $this->freshRecord($record)->financier_number);
        }
    }

    public function test_inline_change_on_a_new_style_record_needs_the_record_to_be_complete(): void
    {
        Financier::create(['financier_number' => '1001', 'name' => self::MARK.' ممول']);
        $branch = Branch::create(['name' => self::MARK.' فرع']);
        $complete = $this->makeRecord(['date' => '2026-02-02', 'financier_number' => '7', 'branch_id' => $branch->id, 'patient_ID' => '400000001', 'phone_number1' => '0591234567']);
        $incomplete = $this->makeRecord(['date' => '2026-02-02', 'financier_number' => '7', 'branch_id' => null]);
        $user = $this->makeUser(['records.view', 'records.update', 'records.financier-number']);
        $put = fn (Record $record) => $this->ajaxAs($user)->put(route('records.update', $record->id), ['financier_number' => '1001']);

        $put($complete)->assertOk();
        $this->assertSame('1001', $this->freshRecord($complete)->financier_number);
        $put($incomplete)->assertStatus(422)->assertJsonValidationErrors('branch_id');
        $this->assertSame('7', $this->freshRecord($incomplete)->financier_number);
    }

    public function test_association_numbers_split_into_budget_number_and_year(): void
    {
        $this->assertSame(['number' => '988', 'year' => 2026], Financier::numberParts('20260988'));
        $this->assertSame(['number' => '1001', 'year' => null], Financier::numberParts('1001'));
    }

    /** سجلات صفحة «جديد»: قبل الحد، أوله، وبعده. @return list<Record> */
    private function records(): array
    {
        return array_map(fn (array $item) => $this->makeRecord([
            'name' => self::MARK.' '.$item[0], 'date' => $item[0], 'phone_number2' => $item[1],
            'operation' => self::MARK.' عملية', 'age' => 20, 'amount' => 100,
        ]), [['2025-12-31', '0560000025'], ['2026-01-01', '0560000026'], ['2027-05-05', '0560000027']]);
    }

    private function ajaxAs(User $user): static
    {
        return $this->actingAs($user)->withHeader('X-Requested-With', 'XMLHttpRequest')->withHeader('Accept', 'application/json');
    }

    private function table(User $user, array $params, string $route = 'records.index'): array
    {
        if (isset($params['filters'])) {
            $params['filters'] = json_encode($params['filters']);
        }

        return $this->ajaxAs($user)->get(route($route, $params + ['draw' => 1, 'start' => 0, 'length' => 500, 'year' => 'recent']))->assertOk()->json();
    }

    /** تواريخ سجلات هذا الاختبار وحدها كما يعرضها الجدول. */
    private function dates(User $user, array $params): array
    {
        $json = $this->table($user, $params + ['length' => 100000]);

        return collect($json['data'])->filter(fn (array $row) => str_starts_with($row['name'], self::MARK))->pluck('date')->values()->all();
    }
}
