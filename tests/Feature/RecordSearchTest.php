<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** البحث في كل الصفحات (خطة 2.2). المالك: G. */
class RecordSearchTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    /** اسم لا يشاركه فيه أي سجل آخر. */
    private const NAME = 'زقزوق';

    /** سجل في كل صفحة بنفس الاسم. @return array<string, Record> */
    private function onEveryPage(string $name = self::NAME, array $attributes = []): array
    {
        $states = [
            'new' => [],
            'nomination' => ['eligible' => true],
            'done' => ['done' => true],
            'rejected' => ['management_status' => 'rejected', 'management_notes' => 'سبب'],
            'archived' => ['archived' => 1],
        ];
        $records = [];
        foreach ($states as $stage => $state) {
            $records[$stage] = $this->makeRecord($state + $attributes + ['name' => $name.' '.$stage]);
        }

        return $records;
    }

    private function search(User $user, array $params): TestResponse
    {
        return $this->ajaxAs($user)->get(route('records.search', $params + ['stage' => 'nomination']));
    }

    /** @return list<int> */
    private function found(User $user, array $params): array
    {
        return array_column($this->search($user, $params)->assertOk()->json('results'), 'id');
    }

    private function contains(string $column, string $term): array
    {
        return ['filters' => json_encode([$column => ['values' => [], 'contains' => $term]])];
    }

    /** @return list<int> أرقام صفوف الجدول */
    private function tableIds(User $user, string $stage, array $params): array
    {
        $response = $this->ajaxAs($user)->get(route(Record::STAGE_ROUTES[$stage], ['draw' => 1, 'length' => 100] + $params))->assertOk();

        return array_column($response->json('data'), 'id');
    }

    public function test_general_search_lists_matches_on_other_pages_with_their_page_and_a_focus_link(): void
    {
        $records = $this->onEveryPage();

        $response = $this->search($this->makeSuperAdmin(), ['q' => 'قزو'])->assertOk()
            ->assertJsonPath('active', true)
            ->assertJsonPath('here', 1)
            ->assertJsonPath('total', 4)
            ->assertJsonPath('archive_hidden', 0);

        $results = collect($response->json('results'))->keyBy('stage');
        $this->assertSame(['new', 'done', 'rejected', 'archived'], $results->keys()->all());
        foreach ($results as $stage => $result) {
            $this->assertSame($records[$stage]->id, $result['id']);
            $this->assertSame(Record::STAGES[$stage], $result['stage_label']);
            $this->assertSame(route(Record::STAGE_ROUTES[$stage], ['focus' => $records[$stage]->id]), $result['url']);
        }
        $this->assertSame(
            [['stage' => 'new', 'stage_label' => 'جديد', 'count' => 1], ['stage' => 'done', 'stage_label' => 'تم التنفيذ', 'count' => 1], ['stage' => 'rejected', 'stage_label' => 'تم الرفض', 'count' => 1], ['stage' => 'archived', 'stage_label' => 'الأرشيف', 'count' => 1]],
            $response->json('pages'),
        );
    }

    public function test_the_focus_link_shows_that_case_on_its_page(): void
    {
        $records = $this->onEveryPage();
        $admin = $this->makeSuperAdmin();

        foreach ($this->search($admin, ['q' => self::NAME])->json('results') as $result) {
            $this->assertSame([$records[$result['stage']]->id], $this->tableIds($admin, $result['stage'], ['focus' => $result['id']]));
            $this->flushHeaders()->actingAs($admin)->get($result['url'])->assertOk()->assertSee('id="rec-focus-bar"', false);
        }
    }

    public function test_id_and_both_phones_are_found_by_part_of_them(): void
    {
        $record = $this->makeRecord(['done' => true, 'name' => 'اسم آخر', 'patient_ID' => '407771239', 'phone_number1' => '0598887771', 'phone_number2' => '0567776662']);
        $admin = $this->makeSuperAdmin();

        foreach (['0777123', '9888777', '777666'] as $term) {
            $this->assertSame([$record->id], $this->found($admin, ['q' => $term]), $term);
        }
        foreach (['patient_ID' => '777123', 'phone_number1' => '888777', 'phone_number2' => '77666'] as $column => $term) {
            $this->assertSame([$record->id], $this->found($admin, $this->contains($column, $term)), $column);
        }
        // فلتر عمود لا يطابق أعمدة غيره
        $this->assertSame([], $this->found($admin, $this->contains('phone_number1', '777666')));
    }

    public function test_arabic_spelling_variants_match_in_both_directions(): void
    {
        $admin = $this->makeSuperAdmin();
        $pairs = [
            ['أحمد زقزوق', 'احمد زقزوق'],
            ['احمد زقزوقان', 'أحمد زقزوقان'],
            ['إيمان آمال زقزوق', 'ايمان امال'],
            ['فاطمة زقزوق', 'فاطمه زقزوق'],
            ['عطيه زقزوق', 'عطية زقزوق'],
            ['يحيى زقزوق', 'يحيي زقزوق'],
            ['مصطفي زقزوق', 'مصطفى زقزوق'],
            ['رامي  سعيد  زقزوق', 'رامي سعيد زقزوق'],
            ['سامي زقزوقو', 'سَامِي   زقزوقو'],
        ];

        foreach ($pairs as [$stored, $typed]) {
            $record = $this->makeRecord(['done' => true, 'name' => $stored]);

            $this->assertContains($record->id, $this->found($admin, ['q' => $typed]), "{$typed} => {$stored}");
            $this->assertContains($record->id, $this->found($admin, $this->contains('name', $typed)), "فلتر {$typed}");
            // نفس التوحيد في جدول الصفحة نفسها: البحث العام وفلتر العمود
            $this->assertContains($record->id, $this->tableIds($admin, 'done', ['q' => $typed]), "جدول {$typed}");
            $this->assertContains($record->id, $this->tableIds($admin, 'done', $this->contains('name', $typed)), "جدول فلتر {$typed}");
            $this->assertSame($stored, $this->freshRecord($record)->name);
        }
    }

    public function test_the_column_filter_value_list_matches_variants_too(): void
    {
        $this->makeRecord(['name' => 'أسامة زقزوق']);

        $this->ajaxAs($this->makeSuperAdmin())
            ->get(route('records.filterOptions', ['column' => 'name', 'q' => 'اسامه زقزوق', 'stage' => 'new']))
            ->assertOk()->assertJsonPath('values', ['أسامة زقزوق']);
    }

    public function test_numbers_match_arabic_digits_separators_and_a_dropped_leading_zero(): void
    {
        $plain = $this->makeRecord(['done' => true, 'patient_ID' => '012340987', 'phone_number1' => '0594443332']);
        $noZero = $this->makeRecord(['done' => true, 'patient_ID' => '55512309', 'phone_number1' => '594440001']);
        $arabic = $this->makeRecord(['done' => true, 'phone_number1' => '٠٥٩٤٤٤٩٩٩٨']);
        $admin = $this->makeSuperAdmin();

        $this->assertSame([$plain->id], $this->found($admin, ['q' => '٠٥٩٤٤٤٣٣٣']));
        $this->assertSame([$plain->id], $this->found($admin, ['q' => '059-444 3332']));
        $this->assertSame([$noZero->id], $this->found($admin, ['q' => '0594440001']));
        $this->assertSame([$noZero->id], $this->found($admin, $this->contains('phone_number1', '059444000')));
        $this->assertSame([$noZero->id], $this->found($admin, $this->contains('patient_ID', '055512309')));
        $this->assertSame([$arabic->id], $this->found($admin, ['q' => '0594449998']));
        $this->assertSame([$arabic->id], $this->found($admin, ['q' => '٥٩٤٤٤٩٩']));
        // الصفر المحذوف يطابق من أول الرقم فقط
        $this->assertSame([], $this->found($admin, ['q' => '04440001']));
        $this->assertSame([$noZero->id], $this->tableIds($admin, 'done', ['q' => '0594440001']));
    }

    public function test_the_general_search_looks_elsewhere_by_identity_columns_only(): void
    {
        $this->makeRecord(['done' => true, 'name' => 'اسم آخر', 'operation' => self::NAME, 'doctor' => self::NAME, 'notes' => self::NAME, 'address' => self::NAME]);

        $this->search($this->makeSuperAdmin(), ['q' => self::NAME])->assertOk()->assertJsonPath('total', 0)->assertJsonPath('results', []);
    }

    public function test_selected_values_and_several_filters_combine_like_the_table(): void
    {
        $first = $this->makeRecord(['done' => true, 'name' => 'منى زقزوق', 'phone_number1' => '0591231231']);
        $second = $this->makeRecord(['archived' => 1, 'name' => 'مني زقزوق', 'phone_number1' => '0597897897']);
        $this->makeRecord(['done' => true, 'name' => 'منى زقزوق الثانية']);
        $admin = $this->makeSuperAdmin();

        // القيمة المختارة من قائمة الصفحة الحالية تُوجد بأي كتابة لها، لا ما يحتويها
        $selected = ['filters' => json_encode(['name' => ['values' => ['منى زقزوق']]])];
        $this->assertSame([$first->id, $second->id], $this->found($admin, $selected));

        $both = ['filters' => json_encode(['name' => ['values' => [], 'contains' => 'منى'], 'phone_number1' => ['values' => ['597897897']]])];
        $this->assertSame([$second->id], $this->found($admin, $both));

        $this->assertSame([$first->id], $this->found($admin, ['q' => '1231231'] + $this->contains('name', 'زقزوق')));
    }

    public function test_nothing_specific_to_search_for_returns_nothing(): void
    {
        $this->onEveryPage();
        $admin = $this->makeSuperAdmin();
        $cases = [
            [],
            ['q' => 'ز'],
            ['q' => '   '],
            ['q' => 'ـــ'],
            ['filters' => 'not json'],
            ['filters' => json_encode(['name' => ['values' => [], 'nonempty' => true]])],
            ['filters' => json_encode(['name' => ['empty' => true]])],
            ['filters' => json_encode(['doctor' => ['values' => [], 'contains' => 'طبيب']])],
            $this->contains('name', 'ز'),
        ];

        foreach ($cases as $params) {
            $this->search($admin, $params)->assertOk()->assertJsonPath('active', false)->assertJsonPath('total', 0)->assertJsonPath('results', []);
        }
        // رموز LIKE نص عادي
        foreach (['%%', '__', '\\\\'] as $term) {
            $this->search($admin, ['q' => $term])->assertOk()->assertJsonPath('total', 0)->assertJsonPath('here', 0);
        }
    }

    public function test_a_long_list_is_capped_per_page_but_counted_in_full(): void
    {
        foreach (range(1, 11) as $i) {
            $this->makeRecord(['done' => true, 'name' => self::NAME.' '.$i, 'date' => sprintf('2025-01-%02d', $i)]);
        }
        $old = $this->makeRecord(['archived' => 1, 'name' => self::NAME, 'date' => '2001-01-01']);

        $response = $this->search($this->makeSuperAdmin(), ['q' => self::NAME])->assertOk()->assertJsonPath('total', 12);

        $results = collect($response->json('results'));
        $this->assertCount(9, $results);
        // الأحدث أولاً، والصفحات القليلة لا تضيع خلف الكثيرة
        $this->assertSame('2025-01-11', $results->first()['date']);
        $this->assertSame($old->id, $results->last()['id']);
        $this->assertSame([11, 1], array_column($response->json('pages'), 'count'));
    }

    public function test_a_branch_user_finds_only_the_records_of_the_branch(): void
    {
        $mine = $this->branch();
        $other = $this->branch();
        $own = $this->makeRecord(['done' => true, 'name' => self::NAME.' لنا', 'branch_id' => $mine->id]);
        $foreign = $this->makeRecord(['done' => true, 'name' => self::NAME.' لهم', 'branch_id' => $other->id]);
        $this->makeRecord(['name' => self::NAME.' بلا فرع']);
        $user = $this->makeUser(['records.view'], ['branch_id' => $mine->id]);

        $response = $this->search($user, ['q' => self::NAME])->assertOk()->assertJsonPath('total', 1)->assertJsonPath('here', 0);
        $this->assertSame([$own->id], array_column($response->json('results'), 'id'));
        $this->assertStringNotContainsString('لهم', json_encode($response->json(), JSON_UNESCAPED_UNICODE));

        $this->search($user, ['focus' => $foreign->id])->assertOk()->assertExactJson(['focus' => null]);
        $this->search($user, ['focus' => $own->id])->assertOk()->assertJsonPath('focus.stage', 'done');
    }

    public function test_a_restricted_profile_neither_matches_nor_receives_hidden_columns(): void
    {
        $record = $this->makeRecord(['done' => true, 'name' => self::NAME, 'patient_ID' => '408880001', 'phone_number1' => '0598880002', 'phone_number2' => '0568880003']);
        $profile = $this->restrictedProfile(['done', 'phone_number1']);
        $user = $this->makeUser(['records.view'], ['column_profile_id' => $profile->id]);

        // البحث بقيمة عمود محجوب لا يجد شيئاً
        foreach (['408880001', '0568880003'] as $term) {
            $this->search($user, ['q' => $term])->assertOk()->assertJsonPath('total', 0)->assertJsonPath('here', 0);
            $this->assertSame([], $this->tableIds($user, 'done', ['q' => $term]));
        }
        // وفلتره يُتجاهل، ولا يتحول الطلب إلى كل السجلات
        foreach (['patient_ID' => '408880001', 'phone_number2' => '0568880003'] as $column => $term) {
            $this->search($user, $this->contains($column, $term))->assertOk()->assertJsonPath('active', false)->assertJsonPath('results', []);
            $this->search($user, ['filters' => json_encode([$column => ['values' => [$term]]])])->assertOk()->assertJsonPath('active', false);
        }
        // فلتر محجوب بقيمة خاطئة لا يؤثر على المطابقة (لا يكشف شيئاً)
        $this->assertSame([$record->id], $this->found($user, ['q' => self::NAME] + $this->contains('patient_ID', '000000')));

        $result = $this->search($user, ['q' => '8880002'])->assertOk()->json('results.0');
        $this->assertSame(['id', 'name', 'phone_number1', 'stage', 'stage_label', 'url'], array_keys($result));

        $config = $this->flushHeaders()->actingAs($user)->get(route('records.index'))->assertOk()->getContent();
        $this->assertSame(['name', 'phone_number1'], $this->searchConfig($config)['columns']);
    }

    public function test_without_the_archive_permission_only_the_number_of_archived_matches_is_told(): void
    {
        $records = $this->onEveryPage(self::NAME, ['patient_ID' => '406660001', 'phone_number1' => '0596660002']);
        $user = $this->makeUser(['records.view']);

        $response = $this->search($user, ['q' => self::NAME])->assertOk()->assertJsonPath('total', 3)->assertJsonPath('archive_hidden', 1);
        $this->assertNotContains($records['archived']->id, array_column($response->json('results'), 'id'));
        $this->assertNotContains('archived', array_column($response->json('pages'), 'stage'));
        $this->assertStringNotContainsString('archived', json_encode($response->json('results')).json_encode($response->json('pages')));

        // حالة في الأرشيف وحده: العدد فقط
        $only = $this->makeRecord(['archived' => 1, 'name' => 'قرقور السري', 'patient_ID' => '405550001']);
        $this->search($user, ['q' => 'قرقور'])->assertOk()->assertExactJson(['active' => true, 'here' => 0, 'total' => 0, 'pages' => [], 'results' => [], 'archive_hidden' => 1]);
        $this->search($user, ['focus' => $only->id])->assertOk()->assertExactJson(['focus' => ['stage' => 'archived', 'stage_label' => 'الأرشيف', 'url' => null]]);

        $this->search($user, ['q' => 'قرقور', 'stage' => 'archived'])->assertForbidden();

        $archivist = $this->makeUser(['records.view', 'records.archive']);
        $this->assertSame([$only->id], $this->found($archivist, ['q' => 'قرقور']));
        $this->search($archivist, ['focus' => $only->id])->assertOk()
            ->assertJsonPath('focus.url', route('records.archived', ['focus' => $only->id]))
            ->assertJsonPath('focus.name', 'قرقور السري');
    }

    public function test_the_endpoint_needs_the_view_permission_and_a_known_page(): void
    {
        $this->get(route('records.search', ['q' => self::NAME]))->assertRedirect(route('login'));
        $this->search($this->makeUser(), ['q' => self::NAME])->assertForbidden();
        $this->search($this->makeSuperAdmin(), ['q' => self::NAME, 'stage' => 'nope'])->assertStatus(422);
        $this->search($this->makeSuperAdmin(), ['focus' => 999999999])->assertOk()->assertExactJson(['focus' => null]);
    }

    public function test_the_page_carries_the_focus_bar_and_the_search_settings(): void
    {
        $admin = $this->makeSuperAdmin();

        $plain = $this->actingAs($admin)->get(route('records.nomination'))->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/id="rec-focus-bar" class="rec-focus"\s+hidden/', $plain);
        $this->assertSame(route('records.search'), $this->searchConfig($plain)['url']);
        $this->assertSame(['name', 'patient_ID', 'phone_number1', 'phone_number2'], $this->searchConfig($plain)['columns']);

        $focused = $this->actingAs($admin)->get(route('records.nomination', ['focus' => 5]))->assertOk()->getContent();
        $this->assertDoesNotMatchRegularExpression('/id="rec-focus-bar" class="rec-focus"\s+hidden/', $focused);
        // زر الإلغاء يفتح الصفحة نفسها بلا focus
        $this->assertStringContainsString('class="rec-focus__cancel" href="'.route('records.nomination').'"', $focused);
    }

    private function searchConfig(string $html): array
    {
        $this->assertSame(1, preg_match('/RecordsPage\.config\.search = (\{.*?\});<\/script>/s', $html, $match), 'إعدادات البحث غير موجودة');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }
}
