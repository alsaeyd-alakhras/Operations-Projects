<?php

namespace Tests\Feature;

use App\Exports\RecordsExport;
use App\Models\Disbursement;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** خطة الدفعة الثالثة: «إغلاق الحالة» بسبب، وعرض أعمدة الإغلاق والقبض والصرف. */
class RecordClosureTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const MARK = 'اختبار الإغلاق';

    private const PAYMENT_KEYS = ['funded_label', 'paid_label', 'paid_amount', 'paid_on_sql', 'disbursement_id'];

    public function test_closing_needs_a_reason_and_other_needs_notes(): void
    {
        $user = $this->closer();
        $record = $this->makeRecord();

        $this->close($user, $record, [])->assertStatus(422)->assertJsonValidationErrors(['closure_reason' => RecordWorkflow::REASON_CLOSURE_NEEDS_REASON]);
        $this->close($user, $record, ['reason' => 'nonsense'])->assertStatus(422)->assertJsonValidationErrors('closure_reason');
        $this->close($user, $record, ['reason' => 'other', 'notes' => '  '])->assertStatus(422)->assertJsonValidationErrors(['closure_notes' => RecordWorkflow::REASON_CLOSURE_NEEDS_NOTES]);
        $this->assertRecordHas($record, ['archived' => 0, 'closure_reason' => null]);

        $this->close($user, $record, ['reason' => 'other', 'notes' => ' انتقل '])->assertOk()->assertJson(['stage' => 'archived', 'stage_label' => 'الأرشيف', 'moved' => true]);
        $this->assertRecordHas($record, ['archived' => 1, 'closure_reason' => 'other', 'closure_notes' => 'انتقل', 'closed_by' => $user->id]);
        $this->assertNotNull($this->freshRecord($record)->closed_at);
        $this->assertStringContainsString('تم إغلاق حالة مريض', Logs::latest('id')->value('message'));
        $this->assertStringContainsString('انتقل', Logs::latest('id')->value('message'));
    }

    public function test_a_done_case_cannot_be_closed_and_the_row_says_why(): void
    {
        $record = $this->makeRecord(['done' => 1]);
        $admin = $this->makeSuperAdmin();

        $this->close($admin, $record, ['reason' => 'death'])->assertStatus(422)->assertJsonValidationErrors(['closure_reason' => RecordWorkflow::REASON_DONE_CANNOT_CLOSE]);
        $this->assertRecordHas($record, ['archived' => 0]);
        $this->assertSame(RecordWorkflow::REASON_DONE_CANNOT_CLOSE, $this->rows($admin, 'done')->json('data.0.flags.close_block'));
    }

    public function test_restoring_clears_the_closure_and_keeps_it_in_the_log_also_for_old_cases(): void
    {
        $user = $this->closer();
        $record = $this->makeRecord();
        $old = $this->makeRecord(['archived' => 1]);

        $this->close($user, $record, ['reason' => 'travelled'])->assertOk();
        $this->restore($user, $record)->assertOk()->assertJson(['stage' => 'new']);
        $this->assertRecordHas($record, ['archived' => 0, 'closure_reason' => null, 'closed_at' => null, 'closed_by' => null]);
        $this->assertStringContainsString('كان سبب الإغلاق: سافر للعلاج', Logs::latest('id')->value('message'));

        $this->restore($user, $old)->assertOk()->assertJson(['stage' => 'new']);
    }

    public function test_the_closed_page_shows_the_closure_and_filters_by_reason(): void
    {
        $user = $this->closer();
        $old = $this->makeRecord(['archived' => 1, 'name' => self::MARK.' قديم', 'date' => '2026-01-01']);
        $record = $this->makeRecord(['name' => self::MARK.' وفاة', 'date' => '2026-01-02']);
        $open = $this->makeRecord(['name' => self::MARK.' مفتوح', 'date' => '2026-01-03']);
        $this->close($user, $record, ['reason' => 'death', 'notes' => 'ملاحظة'])->assertOk();

        $rows = $this->rows($user, 'archived', ['q' => self::MARK])->assertOk()->json('data');
        $this->assertSame([Record::CLOSURE_UNKNOWN_LABEL, 'وفاة'], array_column($rows, 'closure_reason_label'));
        $this->assertSame($user->name, $rows[1]['closed_by_name']);
        $this->assertSame(now()->format('Y-m-d'), $rows[1]['closed_at_label']);
        $this->assertSame('ملاحظة', $rows[1]['closure_notes']);

        foreach (['archived', 'all'] as $page) {
            $ids = fn (array $values) => array_column($this->rows($user, $page, ['q' => self::MARK, 'filters' => json_encode(['closure_reason' => ['values' => $values]])])->json('data'), 'id');
            $this->assertSame([$record->id], $ids(['death']), $page);
            // «غير محدد» لا يشمل المفتوحة في «الكل»
            $this->assertSame([$old->id], $ids(['unknown']), $page);
            $this->assertSame([$old->id, $record->id], $ids(['death', 'unknown']), $page);
        }

        $export = $this->export($user, ['stage' => 'all', 'q' => self::MARK]);
        $headings = $export->headings();
        $this->assertNotContains('الأرشفة', $headings);
        $this->assertSame([Record::CLOSURE_UNKNOWN_LABEL, 'وفاة', null], array_column($export->array(), array_search('سبب الإغلاق', $headings, true)));

        $viewer = $this->makeUser(['records.view']);
        $this->assertStringNotContainsString('data-column="closure_reason"', $this->page($viewer, 'all'));
        $this->assertStringContainsString('data-column="closure_reason"', $this->page($user, 'all'));
        $this->assertNotContains($open->id, array_column($rows, 'id'));
    }

    public function test_search_shows_the_reason_of_closed_matches_to_archive_holders_only(): void
    {
        $record = $this->makeRecord(['name' => self::MARK.' مغلق', 'archived' => 1, 'closure_reason' => 'martyr']);

        $holder = $this->makeUser(['records.view', 'records.archive']);
        $this->ajaxAs($holder)->get(route('records.search', ['q' => self::MARK]))->assertOk()
            ->assertJsonPath('results.0.id', $record->id)->assertJsonPath('results.0.closure_reason_label', 'استشهاد');

        $response = $this->ajaxAs($this->makeUser(['records.view']))->get(route('records.search', ['q' => self::MARK]))->assertOk();
        $this->assertSame([], $response->json('results'));
        $this->assertSame(1, $response->json('archive_hidden'));
    }

    public function test_payment_columns_show_funded_paid_and_the_amount_for_financial_users(): void
    {
        $paid = $this->paidRecord(funded: false);
        $unpaid = $this->makeRecord(['done' => 1, 'name' => self::MARK.' لم يصرف', 'date' => '2026-02-02']);
        $admin = $this->makeSuperAdmin();

        $rows = $this->rows($admin, 'done', ['q' => self::MARK])->assertOk()->json('data');
        $this->assertSame([$paid->id, $unpaid->id], array_column($rows, 'id'));
        $this->assertSame(['لا', 'لا'], array_column($rows, 'funded_label'));
        $this->assertSame(['2026-03-04', 'لم يُصرف'], array_column($rows, 'paid_label'));
        $this->assertSame([350, null], array_column($rows, 'paid_amount'));

        $ids = fn (string $column, string $value) => array_column($this->rows($admin, 'done', ['q' => self::MARK, 'filters' => json_encode([$column => ['values' => [$value]]])])->json('data'), 'id');
        $this->assertSame([$paid->id], $ids('paid', '1'));
        $this->assertSame([$unpaid->id], $ids('paid', '0'));
        $this->assertSame([], $ids('funded', '1'));

        $headings = $this->export($admin, ['stage' => 'done', 'q' => self::MARK])->headings();
        foreach (['قبض المال', 'الصرف', 'المبلغ المصروف'] as $heading) {
            $this->assertContains($heading, $headings);
        }
        $this->assertNotContains('قبض المال', $this->export($admin, ['stage' => 'new'])->headings());

        // بلا صلاحية مالية: لا مبلغ
        $viewer = $this->makeUser(['records.view', 'records.exportexcel', 'records.update']);
        $row = $this->rows($viewer, 'done', ['q' => self::MARK])->json('data.0');
        $this->assertSame('2026-03-04', $row['paid_label']);
        $this->assertNull($row['paid_amount']);
        $this->assertNotContains('المبلغ المصروف', $this->export($viewer, ['stage' => 'done', 'q' => self::MARK])->headings());
        $this->assertArrayNotHasKey('paid_amount', $this->ajaxAs($viewer)->get(route('records.edit', $paid->id))->assertOk()->json());
    }

    public function test_a_funded_paid_case_is_completed_and_listed_there(): void
    {
        $record = $this->paidRecord(funded: true);
        $admin = $this->makeSuperAdmin();

        $row = $this->rows($admin, 'completed', ['q' => self::MARK])->assertOk()->json('data.0');
        $this->assertSame($record->id, $row['id']);
        $this->assertSame('نعم', $row['funded_label']);
        $this->assertSame(0, $this->rows($admin, 'done', ['q' => self::MARK])->json('count'));
        $this->assertStringContainsString('data-column="paid"', $this->page($admin, 'completed'));
        // المكتملة منفذة
        $this->assertSame(1, (int) Record::whereKey($record->id)->where('done', 1)->count());
    }

    public function test_branch_users_get_no_payment_data(): void
    {
        $branch = $this->branch();
        $this->paidRecord(funded: true, attributes: ['branch_id' => $branch->id]);
        $this->paidRecord(funded: false, attributes: ['branch_id' => $branch->id]);
        $user = $this->makeUser(['records.view', 'records.exportexcel', 'records.financial', 'records.done'], ['branch_id' => $branch->id]);

        foreach (['completed', 'done', 'all'] as $page) {
            $data = $this->rows($user, $page, ['q' => self::MARK])->assertOk()->json('data');
            $this->assertNotEmpty($data, $page);
            foreach ($data as $row) {
                foreach (self::PAYMENT_KEYS as $key) {
                    $this->assertNull($row[$key] ?? null, $page.' '.$key);
                }
            }
            $this->assertStringNotContainsString(Record::PAID_LOCK_MESSAGE, json_encode($data, JSON_UNESCAPED_UNICODE));

            $export = $this->export($user, ['stage' => $page, 'q' => self::MARK]);
            $this->assertSame([], array_values(array_intersect($export->headings(), ['قبض المال', 'الصرف', 'المبلغ المصروف'])), $page);
            $this->assertStringNotContainsString('data-column="paid"', $this->page($user, $page));
        }

        // شريحة الصرف لا تكشف شيئاً
        $this->assertSame(1, $this->rows($user, 'done', ['q' => self::MARK, 'payment' => 'unpaid'])->json('count'));
    }

    public function test_listing_does_not_query_per_row(): void
    {
        $admin = $this->makeSuperAdmin();
        $this->paidRecord(funded: false);
        $count = function () use ($admin) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            Record::forgetFundedNumbers();
            $this->rows($admin, 'done', ['q' => self::MARK])->assertOk();
            DB::disableQueryLog();

            return count(array_filter(DB::getQueryLog(), fn (array $query) => preg_match('/from `(disbursements|financiers)`/', $query['query']) && ! str_contains($query['query'], 'from `records`')));
        };
        $one = $count();
        $this->paidRecord(funded: false);
        $this->paidRecord(funded: false);

        $this->assertSame($one, $count());
    }

    public function test_header_and_totals_cells_match_on_every_page(): void
    {
        $users = [$this->makeSuperAdmin(), $this->makeUser(['records.view', 'records.archive']), $this->makeUser(['records.view'], ['branch_id' => $this->branch()->id])];

        foreach ($users as $user) {
            foreach (array_keys(Record::PAGE_ROUTES) as $page) {
                if ($page === 'archived' && ! $user->can('archive', Record::class)) {
                    continue;
                }
                $html = $this->page($user, $page);
                $this->assertSame(1, preg_match('/<table id="records-table".*?<thead>(.*?)<\/thead>\s*<tfoot>(.*?)<\/tfoot>/s', $html, $table), $page);
                $this->assertSame(preg_match_all('/<th[\s>]/', $table[1]), preg_match_all('/<td[\s>]/', $table[2]), $page);
            }
        }
    }

    private function closer(): User
    {
        return $this->makeUser(['records.view', 'records.archive', 'records.archived', 'records.exportexcel']);
    }

    private function paidRecord(bool $funded, array $attributes = []): Record
    {
        $number = (string) random_int(500000, 999999);
        Financier::forceCreate(['financier_number' => $number, 'name' => 'ممول '.$number, 'push_project' => (int) $funded]);

        return $this->makeRecord($attributes + [
            'name' => self::MARK.' مصروف',
            'date' => '2026-02-01',
            'done' => 1,
            'financier_number' => $number,
            'disbursement_id' => Disbursement::create(['paid_on' => '2026-03-04'])->id,
            'paid_amount' => 350,
        ]);
    }

    private function close(User $user, Record $record, array $data): TestResponse
    {
        return $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'archived'] + $data);
    }

    private function restore(User $user, Record $record): TestResponse
    {
        return $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'restore']);
    }

    private function rows(User $user, string $page, array $params = []): TestResponse
    {
        return $this->ajaxAs($user)->get(route(Record::PAGE_ROUTES[$page], ['draw' => 1, 'start' => 0, 'length' => 100] + $params));
    }

    private function page(User $user, string $page): string
    {
        return $this->flushHeaders()->actingAs($user)->get(route(Record::PAGE_ROUTES[$page]))->assertOk()->getContent();
    }

    private function export(User $user, array $payload): RecordsExport
    {
        Excel::fake();
        Excel::matchByRegex();
        $this->actingAs($user)->post(route('records.export'), $payload + ['filters' => '{}'])->assertOk();

        $export = null;
        Excel::assertDownloaded('/xlsx$/', function (RecordsExport $downloaded) use (&$export) {
            $export = $downloaded;

            return true;
        });

        return $export;
    }
}
