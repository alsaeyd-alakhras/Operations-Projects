<?php

namespace Tests\Feature;

use App\Models\Disbursement;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordLanding;
use App\Services\RecordWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** خطة 1.2 و1.3 و2.1: صفحات المراحل، الانتقال بينها، «تمت»، الأرشفة، الأعداد، التصدير، الأحداث. */
class RecordStagePagesTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const SECRETARY = ['records.view', 'records.create', 'records.update', 'records.date', 'records.archive', 'records.archived'];

    private const MANAGER = ['records.view', 'records.management'];

    private const OPERATOR = ['records.view', 'records.done'];

    private const REPORTS = ['records.view', 'records.export', 'records.exportexcel'];

    // ===== الصفحات =====

    public function test_each_page_lists_counts_and_totals_only_its_own_records(): void
    {
        $records = $this->oneRecordPerStage();
        $admin = $this->makeSuperAdmin();

        foreach (Record::STAGES as $stage => $label) {
            $json = $this->listing($admin, $stage)->assertOk()->assertJsonPath('count', 1)->assertJsonPath('recordsFiltered', 1)->json();

            $this->assertSame([$records[$stage]->id], array_column($json['data'], 'id'), $stage);
            $this->assertSame($stage, $json['data'][0]['flags']['stage']);
            $this->assertEquals($records[$stage]->amount, $json['totals']['amount'], $stage);
        }
    }

    public function test_every_page_needs_the_view_ability_and_the_archive_its_own(): void
    {
        $nobody = $this->makeUser(['records.archive']);
        $viewer = $this->makeUser(['records.view']);

        foreach (Record::STAGE_ROUTES as $stage => $route) {
            $this->actingAs($nobody)->get(route($route))->assertForbidden();
            $this->actingAs($viewer)->get(route($route))->assertStatus($stage === 'archived' ? 403 : 200);
        }
        $this->actingAs($nobody)->get(route('records.stageCounts'))->assertForbidden();
    }

    public function test_only_the_new_page_has_add_and_import(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (Record::STAGE_ROUTES as $stage => $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            foreach (['id="createNew"', 'id="importPage"'] as $control) {
                $stage === 'new' ? $this->assertStringContainsString($control, $html, $stage) : $this->assertStringNotContainsString($control, $html, $stage);
            }
            foreach (['id="records-table"', 'id="editForm"', 'id="doneModal"', 'id="rejectModal"', 'id="reasonModal"', 'js/records/stages.js'] as $part) {
                $this->assertStringContainsString($part, $html, $stage.' '.$part);
            }
        }
    }

    public function test_page_config_points_at_the_current_page(): void
    {
        $admin = $this->makeSuperAdmin();

        foreach (Record::STAGE_ROUTES as $stage => $route) {
            $config = $this->pageConfig($admin, route($route));

            $this->assertSame($stage, $config['stage']);
            $this->assertSame($stage === 'new' ? 'index' : $stage, $config['page']);
            $this->assertSame($stage === 'archived' ? 1 : 0, $config['archived']);
            $this->assertSame(route($route), $config['urls']['index']);
            $this->assertSame(route('records.stageCounts'), $config['urls']['stageCounts']);
        }
        $this->assertFalse($this->pageConfig($this->makeUser(['records.view']), route('records.index'))['can']['viewArchive']);
    }

    public function test_tabs_show_every_page_with_its_count_and_hide_the_archive_from_those_who_cannot_open_it(): void
    {
        // الأعداد هنا على كل السنوات؛ حد العرض الافتراضي مختبر في RecordRecentViewTest
        config(['records.default_from_year' => 0]);
        $this->oneRecordPerStage();
        $counts = Record::stageCounts();
        $counts['all'] = array_sum($counts);

        $html = $this->actingAs($this->makeSuperAdmin())->get(route('records.nomination'))->assertOk()->getContent();
        $tabs = $this->tabs($html);
        $this->assertSame(Record::TAB_ORDER, array_keys($tabs));
        foreach ($tabs as $stage => $count) {
            $this->assertSame($counts[$stage], $count, $stage);
        }
        $this->assertSame(1, preg_match('/class="rec-tab is-active"[^>]*data-stage="nomination"/', $html));

        $viewer = $this->makeUser(['records.view']);
        $this->assertArrayNotHasKey('archived', $this->tabs($this->actingAs($viewer)->get(route('records.index'))->getContent()));
        $this->ajaxAs($viewer)->get(route('records.stageCounts'))->assertOk()
            ->assertExactJson(['counts' => array_merge(array_diff_key($counts, ['archived' => 0]), ['all' => $counts['all'] - $counts['archived']])]);
        $this->ajaxAs($this->makeSuperAdmin())->get(route('records.stageCounts'))->assertExactJson(['counts' => $counts]);
    }

    public function test_a_branch_user_never_sees_other_branches_rows_or_counts(): void
    {
        // سجلات قديمة التاريخ لفحص قيد الفرع، فبدون حد العرض الافتراضي
        config(['records.default_from_year' => 0]);
        $mine = $this->branch();
        $other = $this->branch();
        $own = $this->oneRecordPerStage($mine->id, ['name' => 'حالة فرعي', 'date' => '2001-05-05']);
        $this->oneRecordPerStage($other->id, ['name' => 'حالة فرع آخر', 'date' => '1999-05-05']);
        $user = $this->makeUser([...self::REPORTS, 'records.archive', 'records.update'], ['branch_id' => $mine->id]);
        Excel::fake();
        $this->fakePdf($printed);

        $this->ajaxAs($user)->get(route('records.stageCounts'))
            ->assertExactJson(['counts' => ['new' => 1, 'nomination' => 1, 'done' => 1, 'completed' => 1, 'rejected' => 1, 'archived' => 1, 'all' => 6]]);

        foreach (Record::STAGE_ROUTES as $stage => $route) {
            $json = $this->listing($user, $stage)->assertOk()->assertJsonPath('count', 1)->json();
            $this->assertSame([$own[$stage]->id], array_column($json['data'], 'id'), $stage);

            // ajaxAs يبقي ترويسات AJAX؛ الصفحة نفسها تُطلب بدونها
            $html = $this->flushHeaders()->actingAs($user)->get(route($route))->assertOk()->getContent();
            $this->assertSame([1, 1, 1, 1, 1, 1, 6], array_values($this->tabs($html)));
            $this->assertStringNotContainsString('حالة فرع آخر', $html);
            $this->assertStringNotContainsString('value="1999"', $html);

            $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'stage' => $stage]))
                ->assertExactJson(['values' => ['حالة فرعي'], 'truncated' => false]);
            $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'stage' => $stage, 'report' => 'basic'])->assertOk();
            $this->assertSame([$own[$stage]->id], $printed['records']->pluck('id')->all(), $stage);
        }
    }

    public function test_filter_options_export_and_print_stay_on_the_requested_page(): void
    {
        $records = $this->oneRecordPerStage();
        $admin = $this->makeSuperAdmin();
        $this->fakePdf($printed);

        foreach (Record::STAGES as $stage => $label) {
            $name = $records[$stage]->name;

            $this->ajaxAs($admin)->get(route('records.filterOptions', ['column' => 'name', 'stage' => $stage, 'archived' => (int) ($stage === 'archived')]))
                ->assertExactJson(['values' => [$name], 'truncated' => false]);
            $this->assertSame([$name], $this->exportRows($admin, ['filters' => '{}', 'stage' => $stage])->pluck('name')->all(), $stage);
            $this->actingAs($admin)->post(route('records.print'), ['filters' => '{}', 'stage' => $stage, 'report' => 'basic'])->assertOk();
            $this->assertSame([$name], $printed['records']->pluck('name')->all(), $stage);
        }
        // فلتر عمود لا يخرج عن الصفحة
        $filters = json_encode(['name' => ['values' => [$records['done']->name]]]);
        $this->assertCount(0, $this->exportRows($admin, ['filters' => $filters, 'stage' => 'new']));
        // بدون stage: «جديد»، أو الأرشيف مع archived=1
        $this->assertSame([$records['new']->id], $this->exportRows($admin, ['filters' => '{}'])->pluck('id')->all());
        $this->assertSame([$records['archived']->id], $this->exportRows($admin, ['filters' => '{}', 'archived' => 1])->pluck('id')->all());
    }

    public function test_the_stage_parameter_cannot_open_the_archive_or_name_an_unknown_page(): void
    {
        $this->oneRecordPerStage();
        $user = $this->makeUser(self::REPORTS);
        Excel::fake();
        PDF::shouldReceive('loadView')->never();

        foreach ([['stage' => 'archived'], ['stage' => 'archived', 'archived' => 0]] as $params) {
            $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name'] + $params))->assertForbidden();
            $this->actingAs($user)->post(route('records.export'), ['filters' => '{}'] + $params)->assertForbidden();
            $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'report' => 'basic'] + $params)->assertForbidden();
        }
        $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'stage' => 'everything']))->assertStatus(422);
        $this->ajaxAs($user)->post(route('records.export'), ['filters' => '{}', 'stage' => ['new', 'done']])->assertStatus(422);
    }

    public function test_focus_shows_one_record_on_its_page_in_the_table_and_the_export(): void
    {
        $first = $this->makeRecord(['done' => 1]);
        $this->makeRecord(['done' => 1]);
        $admin = $this->makeSuperAdmin();

        $this->listing($admin, 'done', ['focus' => $first->id])->assertJsonPath('count', 1)->assertJsonPath('data.0.id', $first->id);
        $this->listing($admin, 'nomination', ['focus' => $first->id])->assertJsonPath('count', 0);
        $this->assertSame([$first->id], $this->exportRows($admin, ['filters' => '{}', 'stage' => 'done', 'focus' => $first->id])->pluck('id')->all());
    }

    // ===== المسار (خطة 1.2) =====

    public function test_the_full_path_from_adding_to_done_and_back(): void
    {
        $branch = $this->branch();
        $secretary = $this->makeUser(self::SECRETARY);
        $office = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $branch->id]);
        $manager = $this->makeUser(self::MANAGER);
        $operator = $this->makeUser(self::OPERATOR);

        $id = $this->ajaxAs($secretary)->post(route('records.store'), $this->strictPayload(['branch_id' => $branch->id]))
            ->assertOk()->assertJson(['stage' => 'new', 'moved' => false])->json('record_id');
        $record = Record::findOrFail($id);
        $this->assertOnlyOnPage($record, 'new');

        // «تمت» لا تنتظر أحداً، وإلغاؤها يرجع الحالة لصفحتها
        $this->markDone($operator, $record)->assertOk()->assertJson(['stage' => 'done']);
        $this->unmarkDone($operator, $record)->assertOk()->assertJson(['stage' => 'new']);
        $this->updateRecord($office, $record, ['eligible' => '1'])->assertOk()
            ->assertJson(['previous_stage' => 'new', 'stage' => 'nomination', 'stage_label' => 'الترشيح', 'stage_url' => route('records.nomination'), 'moved' => true]);
        $this->assertOnlyOnPage($record, 'nomination');

        $this->decide($manager, $record, ['management_status' => 'pending'])->assertOk()->assertJson(['moved' => false]);
        $this->assertRecordHas($record, ['done' => 0, 'done_at' => null]);

        $this->decide($manager, $record, ['management_status' => 'approved'])->assertOk()->assertJson(['stage' => 'nomination']);
        $this->markDone($operator, $record)->assertOk()
            ->assertJson(['done' => true, 'record_id' => $id, 'previous_stage' => 'nomination', 'stage' => 'done', 'stage_url' => route('records.done'), 'moved' => true]);
        $this->assertOnlyOnPage($record, 'done');
        $this->assertSame($operator->id, (int) $this->freshRecord($record)->done_by);

        // «تمت» تقفل قرار الإدارة ورد المكتب
        $this->decide($manager, $record, ['management_status' => 'rejected', 'management_notes' => 'سبب'])
            ->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_DONE_LOCKS_DECISION]);
        $this->updateRecord($office, $record, ['eligible' => '0', 'branch_notes' => 'تأخر'])->assertStatus(422);

        // الضغط مرتين لا يغير شيئاً
        $this->markDone($operator, $record)->assertOk()->assertJson(['moved' => false]);

        $this->unmarkDone($operator, $record)->assertOk()->assertJson(['done' => false, 'previous_stage' => 'done', 'stage' => 'nomination', 'moved' => true]);
        $this->assertOnlyOnPage($record, 'nomination');
        $this->assertRecordHas($record, ['done' => 0, 'done_at' => null, 'done_by' => null]);
    }

    public function test_rejection_by_the_office_and_management_decisions_move_between_pages(): void
    {
        $branch = $this->branch();
        $office = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $branch->id]);
        $manager = $this->makeUser(self::MANAGER);
        $operator = $this->makeUser(self::OPERATOR);
        $record = $this->makeRecord(['branch_id' => $branch->id]);

        $this->updateRecord($office, $record, ['eligible' => '0'])->assertStatus(422)->assertJsonValidationErrors('branch_notes');
        $this->assertOnlyOnPage($record, 'new');
        $this->updateRecord($office, $record, ['eligible' => '0', 'branch_notes' => 'غير مستحق'])->assertOk()->assertJson(['stage' => 'rejected', 'moved' => true]);
        $this->assertOnlyOnPage($record, 'rejected');

        $this->decide($manager, $record, ['management_status' => 'approved'])->assertOk()->assertJson(['previous_stage' => 'rejected', 'stage' => 'nomination']);
        $this->assertOnlyOnPage($record, 'nomination');
        // بعد قرار الإدارة لا يعدّل المكتب رده
        $this->updateRecord($office, $record, ['eligible' => '1'])->assertStatus(422)->assertJsonValidationErrors(['eligible' => RecordWorkflow::REASON_DECIDED_LOCKS_BRANCH_REPLY]);

        $this->decide($manager, $record, ['management_status' => 'rejected', 'management_notes' => ' '])->assertStatus(422)->assertJsonValidationErrors('management_notes');
        $this->decide($manager, $record, ['management_status' => 'rejected', 'management_notes' => 'خارج الأولوية'])->assertOk()->assertJson(['stage' => 'rejected']);
        $this->assertOnlyOnPage($record, 'rejected');
        $this->markDone($operator, $record)->assertOk()->assertJson(['previous_stage' => 'rejected', 'stage' => 'done']);
        $this->unmarkDone($operator, $record)->assertOk()->assertJson(['stage' => 'rejected']);

        // سحب القرار يرجع الحالة إلى صفحة رد المكتب
        $this->decide($manager, $record, ['management_status' => ''])->assertOk()->assertJson(['stage' => 'rejected', 'moved' => false]);
    }

    public function test_records_without_branch_are_done_directly_from_the_new_page(): void
    {
        $operator = $this->makeUser(self::OPERATOR);
        $legacy = $this->fullRecord(['done' => 0]);
        $new = $this->makeRecord();

        $this->markDone($operator, $new)->assertOk()->assertJson(['previous_stage' => 'new', 'stage' => 'done']);
        $this->assertOnlyOnPage($new, 'done');

        $this->markDone($operator, $legacy)->assertOk()->assertJson(['previous_stage' => 'new', 'stage' => 'done']);
        $this->assertOnlyOnPage($legacy, 'done');
        $this->unmarkDone($operator, $legacy)->assertOk()->assertJson(['stage' => 'new']);
        $this->assertOnlyOnPage($legacy, 'new');
    }

    public static function pagesBeforeArchive(): array
    {
        return [
            'جديد' => ['new', []],
            'الترشيح' => ['nomination', ['eligible' => true]],
            'تم الرفض' => ['rejected', ['management_status' => 'rejected', 'management_notes' => 'سبب']],
        ];
    }

    #[DataProvider('pagesBeforeArchive')]
    public function test_archiving_from_any_page_and_restoring_returns_to_the_computed_page(string $stage, array $state): void
    {
        $user = $this->makeUser(self::SECRETARY);
        $record = $this->makeRecord($state);
        $this->assertOnlyOnPage($record, $stage);

        $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'archived', 'reason' => 'travelled'])
            ->assertOk()->assertJson(['previous_stage' => $stage, 'stage' => 'archived', 'stage_url' => route('records.archived'), 'moved' => true]);
        $this->assertOnlyOnPage($record, 'archived');

        // لا «تمت» ولا إلغاؤها ولا قرار ما دامت في الأرشيف
        $admin = $this->makeSuperAdmin();
        $action = $this->markDone($admin, $record);
        $action->assertStatus(422)->assertJsonValidationErrors(['done' => RecordWorkflow::REASON_ARCHIVED]);
        $this->decide($admin, $record, ['management_status' => 'approved'])->assertStatus(422)->assertJsonValidationErrors('management_status');

        $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'restore'])
            ->assertOk()->assertJson(['previous_stage' => 'archived', 'stage' => $stage, 'moved' => true]);
        $this->assertOnlyOnPage($record, $stage);
    }

    public function test_a_branch_user_cannot_archive_or_restore(): void
    {
        $branch = $this->branch();
        $user = $this->makeUser(['records.view', 'records.archived'], ['branch_id' => $branch->id]);
        $record = $this->makeRecord(['branch_id' => $branch->id]);

        $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'archived', 'reason' => 'travelled'])->assertForbidden();
        $this->assertRecordHas($record, ['archived' => 0]);
    }

    // ===== صلاحية «تمت» =====

    public function test_done_and_undo_need_the_ability_and_refuse_branches_and_hidden_columns(): void
    {
        $branch = $this->branch();
        $open = $this->makeRecord(['branch_id' => $branch->id, 'eligible' => true, 'management_status' => 'approved']);
        $done = $this->makeRecord(['branch_id' => $branch->id, 'eligible' => true, 'management_status' => 'approved', 'done' => 1]);
        $refused = [
            $this->makeUser(['records.view', 'records.update', 'records.management']),
            $this->makeUser([...self::OPERATOR, 'records.update'], ['branch_id' => $branch->id]),
            $this->makeUser(self::OPERATOR, ['column_profile_id' => $this->restrictedProfile(['notes'])->id]),
        ];

        foreach ($refused as $user) {
            $this->markDone($user, $open)->assertForbidden();
            $this->unmarkDone($user, $done)->assertForbidden();
        }
        $this->assertRecordHas($open, ['done' => 0]);
        $this->assertRecordHas($done, ['done' => 1]);

        $allowed = $this->makeUser(self::OPERATOR, ['column_profile_id' => $this->restrictedProfile(['done'])->id]);
        $this->markDone($allowed, $open)->assertOk();
        $this->unmarkDone($allowed, $done)->assertOk();

        // مستخدم الفرع لا يصل لسجل فرع آخر أصلاً
        $stranger = $this->makeUser(self::OPERATOR, ['branch_id' => $this->branch()->id]);
        $this->markDone($stranger, $done)->assertNotFound();
        $this->decide($this->makeUser(self::MANAGER, ['branch_id' => $stranger->branch_id]), $done, ['management_notes' => 'x'])->assertNotFound();
    }

    public function test_done_actions_need_a_signed_in_user(): void
    {
        $record = $this->fullRecord(['done' => 0]);

        $this->post(route('records.markDone', $record->id))->assertRedirect();
        $this->delete(route('records.unmarkDone', $record->id))->assertRedirect();
        $this->assertRecordHas($record, ['done' => 0]);
    }

    // ===== ما يصل لصفوف الجدول =====

    public function test_rows_say_what_the_user_may_do_and_why_not(): void
    {
        $branchId = $this->branch()->id;
        $this->makeRecord(['branch_id' => $branchId]);
        $user = $this->makeUser([...self::OPERATOR, 'records.management']);

        $flags = $this->listing($user, 'new')->json('data.0.flags');
        $this->assertTrue($flags['can_mark_done']);
        $this->assertTrue($flags['can_decide']);
        $this->assertNull($flags['decision_block']);
        $this->assertNull($flags['done_block']);

        $this->fullRecord(['done' => 1]);
        $flags = $this->listing($user, 'done')->json('data.0.flags');
        $this->assertTrue($flags['can_unmark_done']);
        $this->assertSame(RecordWorkflow::REASON_DONE_LOCKS_DECISION, $flags['decision_block']);
    }

    public function test_the_rejected_page_carries_who_rejected_and_why_unless_the_column_is_hidden(): void
    {
        $this->makeRecord(['eligible' => false, 'branch_notes' => 'سبب المكتب', 'date' => '2001-01-01']);
        $this->makeRecord(['eligible' => true, 'management_status' => 'rejected', 'management_notes' => 'سبب الإدارة', 'date' => '2002-01-01']);

        $rows = $this->listing($this->makeSuperAdmin(), 'rejected')->json('data');
        $this->assertSame(['by' => 'المكتب', 'reason' => 'سبب المكتب', 'hidden' => false], $rows[0]['rejection']);
        $this->assertSame(['by' => 'الإدارة', 'reason' => 'سبب الإدارة', 'hidden' => false], $rows[1]['rejection']);

        $restricted = $this->makeUser(['records.view'], ['column_profile_id' => $this->restrictedProfile(['date'])->id]);
        $response = $this->listing($restricted, 'rejected');
        $this->assertSame([true, true], array_column(array_column($response->json('data'), 'rejection'), 'hidden'));
        $this->assertStringNotContainsString('سبب', json_encode($response->json('data'), JSON_UNESCAPED_UNICODE));

        $this->makeRecord();
        $this->assertNull($this->listing($this->makeSuperAdmin(), 'new')->json('data.0.rejection'));
    }

    // ===== جهة الترشيح والإقرار =====

    public function test_the_nomination_source_column_is_listed_filtered_and_exported(): void
    {
        $legacy = $this->fullRecord(['done' => 0, 'date' => '2001-01-01']);
        $secretariat = $this->makeRecord(['date' => '2002-01-01']);
        $institution = $this->makeRecord(['nomination_source' => 'institution', 'date' => '2003-01-01']);
        $admin = $this->makeSuperAdmin();
        $ids = fn (array $filter) => array_column($this->listing($admin, 'new', ['filters' => json_encode(['nomination_source' => $filter])])->json('data'), 'id');

        $this->assertSame([$institution->id], $ids(['values' => ['institution']]));
        $this->assertSame([$legacy->id], $ids(['values' => [], 'empty' => true]));
        $this->assertSame([$legacy->id, $secretariat->id], $ids(['values' => ['yafa_secretariat'], 'empty' => true]));
        $this->assertSame([null, 'سكرتاريا يافا', 'مؤسسة'], array_column($this->listing($admin, 'new')->json('data'), 'nomination_source_label'));

        $export = $this->export($admin, ['filters' => '{}', 'stage' => 'new']);
        $column = array_search('جهة الترشيح', $export->headings(), true);
        $this->assertNotFalse($column);
        $this->assertSame(['', 'سكرتاريا يافا', 'مؤسسة'], array_column($export->array(), $column));

        // محجوبة عن ملف أعمدة مقيّد لا يشملها: لا قيمة ولا تصفية
        $restricted = $this->makeUser(self::REPORTS, ['column_profile_id' => $this->restrictedProfile(['date'])->id]);
        $response = $this->listing($restricted, 'new', ['filters' => json_encode(['nomination_source' => ['values' => ['institution']]])])->assertJsonPath('count', 3);
        $this->assertSame([null, null, null], array_column($response->json('data'), 'nomination_source_label'));
        $export = $this->export($restricted, ['filters' => '{}', 'stage' => 'new']);
        $this->assertSame(['', '', ''], array_column($export->array(), array_search('جهة الترشيح', $export->headings(), true)));
    }

    public function test_the_export_has_the_consent_column_only_for_those_who_may_see_it(): void
    {
        $branch = $this->branch();
        $this->makeRecord(['branch_id' => $branch->id, 'consent_path' => 'consents/a.pdf', 'date' => '2001-01-01']);
        $this->makeRecord(['branch_id' => $branch->id, 'date' => '2002-01-01']);

        $export = $this->export($this->makeUser(self::REPORTS), ['filters' => '{}', 'stage' => 'new']);
        $column = array_search('ملف الخروج', $export->headings(), true);
        $this->assertNotFalse($column);
        $this->assertSame(['مرفوع', 'لم يُرفع'], array_column($export->array(), $column));

        $hidden = [
            $this->makeUser(self::REPORTS, ['branch_id' => $branch->id]),
            $this->makeUser(self::REPORTS, ['column_profile_id' => $this->restrictedProfile(['date'])->id]),
        ];
        foreach ($hidden as $user) {
            $export = $this->export($user, ['filters' => '{}', 'stage' => 'new']);
            $this->assertCount(2, $export->array());
            $this->assertNotContains('ملف الخروج', $export->headings());
        }
    }

    // ===== قوائم الاقتراحات =====

    public function test_modal_suggestions_are_sent_only_for_allowed_columns(): void
    {
        $this->makeRecord(['name' => 'اسم-مقترح', 'doctor' => 'طبيب-مقترح', 'operation' => 'عملية-مقترحة', 'financier_number' => '987001', 'anesthesia' => 'تخدير-مقترح', 'patient_ID' => '900000001']);

        $view = $this->actingAs($this->makeSuperAdmin())->get(route('records.index'))->assertOk();
        $this->assertContains('طبيب-مقترح', $view->viewData('doctors'));

        $restricted = $this->makeUser(['records.view', 'records.update'], ['column_profile_id' => $this->restrictedProfile(['operation'])->id]);
        $view = $this->actingAs($restricted)->get(route('records.index'))->assertOk();
        $this->assertSame(['اسم-مقترح'], array_values(array_intersect($view->viewData('names'), ['اسم-مقترح'])));
        $this->assertContains('عملية-مقترحة', $view->viewData('operations'));
        foreach (['doctors', 'anesthesias', 'pat_ids', 'user_names'] as $list) {
            $this->assertSame([], $view->viewData($list), $list);
        }
        foreach (['طبيب-مقترح', '987001', 'تخدير-مقترح', '900000001'] as $value) {
            $this->assertStringNotContainsString($value, $view->getContent(), $value);
        }
    }

    // ===== الناف والصفحة الأولى =====

    public function test_the_yafa_menu_links_each_allowed_page(): void
    {
        $links = fn (User $user) => $this->actingAs($user)->get(route('records.index'))->assertOk()->getContent();
        $has = fn (string $html, string $route) => str_contains($html, 'href="'.route($route).'"');
        $menu = fn (string $html) => substr($html, strpos($html, 'id="navbarSupportedContent"'), strpos($html, '</nav>') - strpos($html, 'id="navbarSupportedContent"'));

        $html = $menu($links($this->makeSuperAdmin()));
        foreach ([...array_values(Record::STAGE_ROUTES), 'financiers.index', 'doctors.index'] as $route) {
            $this->assertTrue($has($html, $route), $route);
        }

        $html = $menu($links($this->makeUser(['records.view'])));
        foreach (['records.index', 'records.nomination', 'records.done', 'records.rejected'] as $route) {
            $this->assertTrue($has($html, $route), $route);
        }
        foreach (['records.archived', 'financiers.index', 'doctors.index'] as $route) {
            $this->assertFalse($has($html, $route), $route);
        }

        $this->assertTrue($has($menu($links($this->makeUser(['records.view', 'doctors.view']))), 'doctors.index'));
    }

    public function test_the_first_page_depends_on_the_user(): void
    {
        $landing = fn (User $user) => RecordLanding::url($user);

        foreach ([
            $this->makeSuperAdmin(),
            $this->makeUser(['records.view', 'records.create']),
            $this->makeUser(['records.view', 'records.management', 'records.done'], ['branch_id' => $this->branch()->id]),
        ] as $user) {
            $this->assertSame(route('records.index'), $landing($user));
        }
        foreach ([['records.view', 'records.management'], ['records.view', 'records.done']] as $abilities) {
            $this->assertSame(route('records.nomination'), $landing($this->makeUser($abilities)));
        }
    }

    // ===== الأحداث =====

    public function test_done_undo_and_decision_changes_are_logged(): void
    {
        $record = $this->fullRecord(['done' => 0, 'name' => 'مريض الأحداث']);
        $user = $this->makeUser([...self::OPERATOR, 'records.management', 'records.update', 'records.date']);
        $lastLog = fn () => Logs::where('user_id', $user->id)->latest('id')->firstOrFail()->message;

        $this->decide($user, $record, ['management_status' => 'approved'])->assertOk();
        $this->assertSame('تغيير قرار الإدارة من «لم يحدد» إلى «موافق» لمريض : مريض الأحداث', $lastLog());

        $this->markDone($user, $record)->assertOk();
        $this->assertSame('تحديد «تمت العملية» لمريض : مريض الأحداث', $lastLog());

        $this->unmarkDone($user, $record)->assertOk();
        $this->assertSame('إلغاء «تمت العملية» لمريض : مريض الأحداث', $lastLog());

        $this->decide($user, $record, ['management_notes' => 'ملاحظة'])->assertOk();
        $this->assertSame('تم تحديث موافقة الإدارة لمريض : مريض الأحداث', $lastLog());

        // مع تعديل آخر من النموذج يبقى الانتقال مذكوراً
        $this->updateRecord($user, $record, $this->formPayload($record, ['operation' => 'عملية أخرى', 'done' => 1, 'management_status' => 'approved']))->assertOk();
        $this->assertSame('تم  تعديل بيانات مريض : مريض الأحداث (تحديد «تمت العملية»)', $lastLog());

        $long = $this->fullRecord(['done' => 0, 'name' => str_repeat('م', 255)]);
        $this->markDone($user, $long)->assertOk();
        $this->assertSame(255, mb_strlen($lastLog()));
    }

    // ===== أدوات =====

    /** @return array<string, Record> سجل في كل صفحة */
    private function oneRecordPerStage(?int $branchId = null, array $attributes = []): array
    {
        $states = [
            'new' => [],
            'nomination' => ['eligible' => true],
            'done' => ['done' => 1],
            // منفذة ومصروفة وممولها مقبوض
            'completed' => ['done' => 1] + $this->paidAndFunded(),
            'rejected' => ['eligible' => false],
            'archived' => ['archived' => 1],
        ];
        $records = [];
        foreach ($states as $stage => $state) {
            $records[$stage] = $this->makeRecord($attributes + $state + ['branch_id' => $branchId]);
        }

        return $records;
    }

    private function paidAndFunded(): array
    {
        $number = (string) random_int(500000, 999999);
        Financier::forceCreate(['financier_number' => $number, 'name' => 'ممول '.$number, 'push_project' => 1]);

        return ['financier_number' => $number, 'disbursement_id' => Disbursement::create(['paid_on' => '2026-01-01'])->id];
    }

    private function listing(User $user, string $stage, array $params = []): TestResponse
    {
        return $this->ajaxAs($user)->get(route(Record::STAGE_ROUTES[$stage], ['draw' => 1] + $params));
    }

    /** السجل يظهر في جدول صفحته وحدها. */
    private function assertOnlyOnPage(Record $record, string $stage): void
    {
        $admin = $this->makeSuperAdmin();
        foreach (array_keys(Record::STAGES) as $candidate) {
            $this->listing($admin, $candidate, ['focus' => $record->id])->assertOk()->assertJsonPath('count', $candidate === $stage ? 1 : 0);
        }
    }

    /** @return array<string, int> المرحلة => العدد من شريط التبويبات */
    private function tabs(string $html): array
    {
        preg_match_all('/data-stage="(\w+)"[^>]*>\s*<span class="rec-tab__label">[^<]*<\/span>\s*<span class="rec-tab__count">([\d,]+)<\/span>/u', $html, $matches);

        return array_combine($matches[1], array_map(fn ($count) => (int) str_replace(',', '', $count), $matches[2]));
    }

    private function markDone(User $user, Record $record): TestResponse
    {
        // «تمت العملية» تحتاج ملف الخروج مرفوعاً أولاً
        Record::withoutEvents(fn () => Record::withoutGlobalScopes()->whereKey($record->id)->whereNull('consent_path')->update(['consent_path' => 'consents/x.pdf', 'consent_name' => 'x.pdf']));

        return $this->ajaxAs($user)->post(route('records.markDone', $record->id));
    }

    private function unmarkDone(User $user, Record $record): TestResponse
    {
        return $this->ajaxAs($user)->delete(route('records.unmarkDone', $record->id));
    }

    private function decide(User $user, Record $record, array $data): TestResponse
    {
        return $this->ajaxAs($user)->post(route('records.management', $record->id), $data);
    }

    private function export(User $user, array $payload): object
    {
        Excel::fake();
        Excel::matchByRegex();
        $this->actingAs($user)->post(route('records.export'), $payload)->assertOk();

        $export = null;
        Excel::assertDownloaded('/xlsx$/', function ($downloaded) use (&$export) {
            $export = $downloaded;

            return true;
        });

        return $export;
    }

    private function exportRows(User $user, array $payload)
    {
        $export = $this->export($user, $payload);

        return (fn () => $this->data)->call($export);
    }

    private function fakePdf(?array &$printed): void
    {
        PDF::shouldReceive('loadView')->andReturnUsing(function (string $view, array $data) use (&$printed) {
            $printed = $data + ['view' => $view];

            return new class
            {
                public function stream()
                {
                    return response('pdf');
                }
            };
        });
    }
}
