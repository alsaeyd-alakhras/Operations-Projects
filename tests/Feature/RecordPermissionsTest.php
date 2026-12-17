<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** 0-أ.3: صلاحيات السجلات تُفحص في السيرفر. */
class RecordPermissionsTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const REPORT_ABILITIES = ['records.view', 'records.export', 'records.exportexcel'];

    // ===== الأرشفة =====

    public function test_archiving_and_restoring_need_the_archived_ability(): void
    {
        $user = $this->makeUser(['records.view', 'records.archive']);
        $record = $this->fullRecord();

        $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'archived', 'reason' => 'travelled'])->assertForbidden();
        $this->assertRecordHas($record, ['archived' => 0]);

        $archived = $this->fullRecord(['archived' => 1]);
        $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $archived->id, 'type' => 'restore'])->assertForbidden();
        $this->assertRecordHas($archived, ['archived' => 1]);
    }

    public function test_archive_response_carries_no_record_data(): void
    {
        foreach ([$this->makeUser(['records.view', 'records.archived']), $this->makeSuperAdmin()] as $user) {
            $record = $this->fullRecord(['done' => 0]);

            $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'archived', 'reason' => 'travelled'])
                ->assertOk()->assertExactJson(['id' => $record->id, 'archived' => 1] + $this->summary($record, 'archived', 'new'));
            $this->ajaxAs($user)->post(route('records.archivedRow'), ['id' => $record->id, 'type' => 'restore'])
                ->assertOk()->assertExactJson(['id' => $record->id, 'archived' => 0] + $this->summary($record, 'new', 'archived'));
        }
    }

    public function test_archive_page_filters_export_and_print_need_the_archive_ability(): void
    {
        $user = $this->makeUser(self::REPORT_ABILITIES);
        $this->fullRecord(['archived' => 1]);
        Excel::fake();
        PDF::shouldReceive('loadView')->never();

        $this->actingAs($user)->get(route('records.archived'))->assertForbidden();
        $this->ajaxAs($user)->get(route('records.archived', ['draw' => 1]))->assertForbidden();
        $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'archived' => 1]))->assertForbidden();
        $this->actingAs($user)->post(route('records.export'), ['filters' => '{}', 'archived' => 1])->assertForbidden();
        $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'archived' => 1, 'report' => 'basic'])->assertForbidden();

        // الصفحة الحالية لا تتأثر
        $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'archived' => 0]))->assertOk();
    }

    public function test_archive_ability_opens_the_archive(): void
    {
        $record = $this->fullRecord(['archived' => 1, 'name' => 'مريض مؤرشف']);
        Excel::fake();
        $this->fakePdf($printed);

        foreach ([$this->makeUser([...self::REPORT_ABILITIES, 'records.archive']), $this->makeSuperAdmin()] as $user) {
            $this->actingAs($user)->get(route('records.archived'))->assertOk();
            $this->ajaxAs($user)->get(route('records.archived', ['draw' => 1]))->assertOk()->assertJsonPath('data.0.id', $record->id);
            $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'archived' => 1]))->assertOk()->assertJsonPath('values.0', 'مريض مؤرشف');
            $this->actingAs($user)->post(route('records.export'), ['filters' => '{}', 'archived' => 1])->assertOk();
            $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'archived' => 1, 'report' => 'basic'])->assertOk();
            $this->assertSame('مريض مؤرشف', $printed['records']->first()['name']);
        }
    }

    // ===== القيم المالية =====

    public function test_table_hides_financial_values_without_the_financial_ability(): void
    {
        $this->fullRecord(['done' => 0]);
        $profile = $this->restrictedProfile(['amount', ...self::FINANCIAL]);

        $users = [$this->makeUser(['records.view']), $this->makeUser(['records.view'], ['column_profile_id' => $profile->id])];
        foreach ($users as $user) {
            $json = $this->ajaxAs($user)->get(route('records.index', ['draw' => 1]))->assertOk()->json();

            foreach (self::FINANCIAL as $key) {
                $this->assertNull($json['data'][0][$key], $key);
                $this->assertArrayNotHasKey($key, $json['totals']);
            }
            // التكلفة تبقى بسلوكها الحالي
            $this->assertEquals(1000, $json['data'][0]['amount']);
        }
    }

    public function test_table_shows_financial_values_with_the_financial_ability(): void
    {
        $this->fullRecord(['done' => 0]);

        foreach ([$this->makeUser(['records.view', 'records.financial']), $this->makeSuperAdmin()] as $user) {
            $json = $this->ajaxAs($user)->get(route('records.index', ['draw' => 1]))->assertOk()->json();

            $this->assertEquals(400, $json['data'][0]['doctor_share']);
            $this->assertEquals(50, $json['data'][0]['private']);
            $this->assertEquals(80, $json['totals']['bed']);
        }
    }

    public function test_edit_modal_data_hides_financial_values_without_the_financial_ability(): void
    {
        $record = $this->fullRecord();
        $profile = $this->restrictedProfile(['amount', ...self::FINANCIAL]);

        $users = [$this->makeUser(['records.update']), $this->makeUser(['records.update'], ['column_profile_id' => $profile->id])];
        foreach ($users as $user) {
            $json = $this->ajaxAs($user)->get(route('records.edit', $record->id))->assertOk()->json();

            foreach (self::FINANCIAL as $key) {
                $this->assertArrayNotHasKey($key, $json);
            }
            $this->assertEquals(1000, $json['amount']);
        }

        foreach ([$this->makeUser(['records.update', 'records.financial']), $this->makeSuperAdmin()] as $user) {
            $this->ajaxAs($user)->get(route('records.edit', $record->id))->assertOk()
                ->assertJson(['doctor_share' => 400, 'anesthesiologists_share' => 120, 'bed' => 80, 'private' => 50]);
        }
    }

    public function test_financial_columns_cannot_be_filtered_or_searched_without_the_ability(): void
    {
        $this->fullRecord(['done' => 0, 'bed' => 80]);
        $this->fullRecord(['done' => 0, 'bed' => 90]);
        $user = $this->makeUser(['records.view']);

        $filtered = ['draw' => 1, 'filters' => json_encode(['bed' => ['values' => ['80']]])];
        $this->ajaxAs($user)->get(route('records.index', $filtered))->assertOk()->assertJsonPath('recordsFiltered', 2)->assertJsonPath('count', 2);
        $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'bed']))->assertOk()->assertJsonPath('values', []);
        // فلتر عمود آخر لا يضيّقه فلتر مالي مرسل معه
        $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'name', 'filters' => ['private' => ['values' => ['12345']]]]))
            ->assertOk()->assertJsonCount(1, 'values');

        $column = fn (string $name, string $search = '') => ['data' => $name, 'name' => $name, 'searchable' => 'true', 'orderable' => 'true', 'search' => ['value' => $search]];
        foreach (['bed', 'records.bed', 'BED'] as $name) {
            // بحث على مستوى العمود وبحث DataTables العام
            $this->ajaxAs($user)->get(route('records.index', ['draw' => 1, 'columns' => [$column($name, '90')]]))
                ->assertOk()->assertJsonPath('recordsFiltered', 2);
            $this->ajaxAs($user)->get(route('records.index', ['draw' => 1, 'columns' => [$column($name)], 'search' => ['value' => '90']]))
                ->assertOk()->assertJsonPath('recordsFiltered', 2);
        }
        $this->ajaxAs($user)->get(route('records.index', ['draw' => 1, 'searchPanes' => ['bed' => ['90']]]))
            ->assertOk()->assertJsonPath('recordsFiltered', 2);

        // الترتيب على عمود مالي يكشف القيم أيضاً
        $ids = fn (string $dir) => array_column($this->ajaxAs($user)->get(route('records.index', ['draw' => 1, 'columns' => [$column('bed')], 'order' => [['column' => 0, 'dir' => $dir]]]))->json('data'), 'id');
        $this->assertSame($ids('asc'), $ids('desc'));
    }

    public function test_financial_filter_still_works_with_the_ability(): void
    {
        $this->fullRecord(['done' => 0, 'bed' => 80]);
        $this->fullRecord(['done' => 0, 'bed' => 90]);

        foreach ([$this->makeUser(['records.view', 'records.financial']), $this->makeSuperAdmin()] as $user) {
            $this->ajaxAs($user)->get(route('records.index', ['draw' => 1, 'filters' => json_encode(['bed' => ['values' => ['80']]])]))
                ->assertOk()->assertJsonPath('count', 1);
        }
    }

    public function test_excel_export_hides_financial_values_without_the_ability(): void
    {
        $this->fullRecord(['done' => 0]);
        $user = $this->makeUser(self::REPORT_ABILITIES);
        $clientData = json_encode([['name' => 'من المتصفح', 'bed' => 80, 'private' => 50, 'doctor_share' => 400, 'anesthesiologists_share' => 120]]);

        // الصفوف من السيرفر فقط: ما يرسله المتصفح في data يُتجاهل
        foreach ([['filters' => '{}'], ['data' => $clientData]] as $payload) {
            $export = $this->excelExport($user, $payload);

            $this->assertNotContains('المبيت', $export->headings());
            $this->assertSame(['مريض قديم'], $this->exportedItems($export)->pluck('name')->all());
            foreach ($this->exportedItems($export) as $item) {
                foreach (self::FINANCIAL as $key) {
                    $this->assertNull($item[$key] ?? null, $key);
                }
            }
        }
    }

    public function test_excel_export_keeps_financial_values_with_the_ability(): void
    {
        $this->fullRecord(['done' => 0]);
        $export = $this->excelExport($this->makeUser([...self::REPORT_ABILITIES, 'records.financial']), ['filters' => '{}']);

        $this->assertContains('المبيت', $export->headings());
        $this->assertEquals(80, $this->exportedItems($export)->first()['bed']);
    }

    public function test_pdf_print_hides_financial_values_without_the_ability(): void
    {
        $this->fullRecord(['done' => 0]);
        $user = $this->makeUser(self::REPORT_ABILITIES);
        $this->fakePdf($printed);
        $clientData = json_encode([['name' => 'من المتصفح', 'amount' => 1, 'bed' => 80, 'private' => 50, 'doctor_share' => 400, 'anesthesiologists_share' => 120]]);

        foreach ([['filters' => '{}'], ['data' => $clientData]] as $payload) {
            $this->actingAs($user)->post(route('records.print'), $payload + ['report' => 'basic'])->assertOk();

            $this->assertSame(['مريض قديم'], $printed['records']->pluck('name')->all());
            foreach (self::FINANCIAL as $key) {
                $this->assertNull($printed['records']->first()[$key], $key);
                $this->assertEquals(0, $printed['recordsTotalArray'][$key], $key);
            }
        }
    }

    public function test_financial_report_needs_the_financial_ability(): void
    {
        $this->fullRecord();
        $user = $this->makeUser(self::REPORT_ABILITIES);
        PDF::shouldReceive('loadView')->never();

        $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'report' => 'mali'])->assertForbidden();
        $this->assertDatabaseMissing('logs', ['type' => 'print', 'user_id' => $user->id]);
    }

    public function test_financial_report_works_with_the_ability(): void
    {
        $this->fullRecord(['done' => 0]);
        $this->fakePdf($printed);

        foreach ([$this->makeUser([...self::REPORT_ABILITIES, 'records.financial']), $this->makeSuperAdmin()] as $user) {
            $this->actingAs($user)->post(route('records.print'), ['filters' => '{}', 'report' => 'mali'])->assertOk();
            $this->assertSame('dashboard.reports.mali', $printed['view']);
            $this->assertEquals(80, $printed['recordsTotalArray']['bed']);
        }
    }

    // ===== تاريخ السجل =====

    public function test_date_is_not_changed_without_the_date_ability(): void
    {
        $user = $this->makeUser(['records.view', 'records.update']);
        $record = $this->fullRecord();

        $this->updateRecord($user, $record, $this->requiredPayload(['date' => '2001-01-01']))->assertOk();
        $this->assertRecordHas($record, ['date' => '2025-03-10', 'name' => 'اسم معدل']);

        $this->updateRecord($user, $record, array_diff_key($this->requiredPayload(), ['date' => null]))->assertOk();
        $this->assertRecordHas($record, ['date' => '2025-03-10']);
    }

    public function test_new_record_gets_today_without_the_date_ability(): void
    {
        $user = $this->makeUser(['records.view', 'records.create']);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'بتاريخ اليوم', 'date' => '2001-01-01']))->assertOk();

        $this->assertSame(now()->format('Y-m-d'), Record::where('name', 'بتاريخ اليوم')->firstOrFail()->date);
    }

    public function test_date_ability_still_sets_the_date(): void
    {
        $user = $this->makeUser(self::EDIT_ABILITIES);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'بتاريخ محدد', 'date' => '2001-01-01']))->assertOk();
        $record = Record::where('name', 'بتاريخ محدد')->firstOrFail();
        $this->assertSame('2001-01-01', $record->date);

        $this->updateRecord($user, $record, $this->strictPayload(['date' => '2002-02-02', 'branch_id' => $record->branch_id]))->assertOk();
        $this->assertRecordHas($record, ['date' => '2002-02-02']);
    }

    // ===== الواجهة والمسارات =====

    public function test_archive_edit_button_follows_the_update_ability(): void
    {
        // public/js/records/table.js يرسم زر التعديل حسب can.update في إعدادات الصفحة
        $creator = $this->makeUser(['records.view', 'records.archive', 'records.create']);
        $this->assertFalse($this->pageConfig($creator, route('records.archived'))['can']['update']);

        $editor = $this->makeUser(['records.view', 'records.archive', 'records.update']);
        $this->assertTrue($this->pageConfig($editor, route('records.archived'))['can']['update']);
    }

    public function test_show_routes_do_not_exist(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord();

        foreach (['records.show', 'users.show', 'financiers.show'] as $name) {
            $this->assertFalse(Route::has($name), $name);
        }
        $this->actingAs($admin)->get('/records/'.$record->id)->assertStatus(405);
        $this->actingAs($admin)->get('/users/'.$admin->id)->assertStatus(405);
    }

    // ===== أدوات =====

    /** رد الانتقال المتوقع (RecordWorkflow::saveSummary). */
    private function summary(Record $record, string $stage, string $previous): array
    {
        return ['record_id' => $record->id, 'stage' => $stage, 'stage_label' => Record::STAGES[$stage], 'stage_url' => route(Record::STAGE_ROUTES[$stage]), 'previous_stage' => $previous, 'moved' => true];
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

    private function excelExport(User $user, array $payload): object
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

    private function exportedItems(object $export)
    {
        return (fn () => $this->data)->call($export);
    }
}
