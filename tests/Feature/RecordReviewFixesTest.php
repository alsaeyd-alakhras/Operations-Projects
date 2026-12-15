<?php

namespace Tests\Feature;

use App\Exports\RecordsExport;
use App\Models\Branch;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Services\RecordWorkflow;
use App\Support\PublicAsset;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Excel as ExcelFormat;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** ما وجدته المراجعة الأمنية قبل الإطلاق. */
class RecordReviewFixesTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    // ===== حفظ نافذة أو صف قديم =====

    public function test_a_save_that_sends_only_the_changed_field_keeps_a_newer_decision_and_done(): void
    {
        $editor = $this->makeSuperAdmin();
        $record = $this->fullRecord(['done' => 0, 'management_status' => 'approved', 'branch_id' => $this->branch()->id, 'eligible' => true]);

        // بعد أن فتح المحرر النافذة: الإدارة رفضت
        $this->ajaxAs($editor)->post(route('records.management', $record->id), ['management_status' => 'rejected', 'management_notes' => 'سبب أحدث'])->assertOk();
        // ثم حفظ المحرر ملاحظة فقط (ما غيّره في النافذة)
        $this->updateRecord($editor, $record, ['notes_2' => 'ملاحظة المحرر'])->assertOk();

        $this->assertRecordHas($record, ['management_status' => 'rejected', 'management_notes' => 'سبب أحدث', 'done' => 0, 'notes_2' => 'ملاحظة المحرر']);
    }

    public function test_the_table_may_send_the_note_or_the_status_alone(): void
    {
        $manager = $this->makeUser(['records.view', 'records.management']);
        $record = $this->fullRecord(['done' => 0, 'management_status' => 'rejected', 'management_notes' => 'سبب', 'branch_id' => $this->branch()->id, 'eligible' => true]);
        $url = route('records.management', $record->id);

        $this->ajaxAs($manager)->post($url, ['management_notes' => 'سبب معدل'])->assertOk()->assertJson(['status' => 'rejected']);
        $this->assertRecordHas($record, ['management_status' => 'rejected', 'management_notes' => 'سبب معدل']);

        $this->ajaxAs($manager)->post($url, ['management_status' => 'approved'])->assertOk()->assertJson(['notes' => 'سبب معدل']);
    }

    public function test_workflow_writes_work_on_the_latest_row(): void
    {
        $record = $this->fullRecord(['done' => 0]);
        DB::table('records')->where('id', $record->id)->update(['management_status' => 'rejected']);

        $seen = RecordWorkflow::withLock($record, fn (Record $locked) => $locked->management_status);

        $this->assertSame('rejected', $seen);
    }

    // ===== الأرشيف =====

    public function test_archived_records_need_the_archive_ability(): void
    {
        $record = $this->fullRecord(['archived' => 1, 'management_notes' => 'سر الأرشيف']);
        $abilities = ['records.view', 'records.update', 'records.delete', 'records.management'];
        $without = $this->makeUser($abilities);

        $this->ajaxAs($without)->get(route('records.edit', $record->id))->assertForbidden();
        $this->updateRecord($without, $record, ['notes_2' => 'تغيير'])->assertForbidden();
        $this->ajaxAs($without)->post(route('records.management', $record->id), [])->assertForbidden();
        $this->ajaxAs($without)->delete(route('records.destroy', $record->id))->assertForbidden();
        $this->assertNotNull(Record::find($record->id));

        $with = $this->makeUser([...$abilities, 'records.archive']);
        $this->ajaxAs($with)->get(route('records.edit', $record->id))->assertOk();
        $this->updateRecord($with, $record, ['notes_2' => 'تغيير'])->assertOk();
    }

    public function test_form_suggestions_do_not_list_archived_names(): void
    {
        $this->makeRecord(['name' => 'اسم من الأرشيف فقط', 'archived' => 1]);
        $this->makeRecord(['name' => 'اسم من الحالات الحالية']);

        $this->actingAs($this->makeUser(['records.view', 'records.create']))->get(route('records.index'))->assertOk()
            ->assertSee('اسم من الحالات الحالية')->assertDontSee('اسم من الأرشيف فقط');
        $this->actingAs($this->makeUser(['records.view', 'records.create', 'records.archive']))->get(route('records.index'))->assertOk()
            ->assertSee('اسم من الأرشيف فقط');
    }

    // ===== الأعمدة المحجوبة والتقارير =====

    public function test_restricted_edit_data_leaves_out_hidden_branch_fields(): void
    {
        $record = $this->fullRecord(['branch_id' => $this->branch()->id, 'eligible' => true, 'branch_notes' => 'رأي المكتب']);
        $profile = $this->restrictedProfile(['phone_number1']);
        $user = $this->makeUser(['records.view', 'records.update'], ['column_profile_id' => $profile->id]);

        $json = $this->ajaxAs($user)->get(route('records.edit', $record->id))->assertOk()->json();

        foreach (['eligible', 'branch_notes', 'branch_id'] as $key) {
            $this->assertArrayNotHasKey($key, $json, $key);
        }
    }

    public function test_single_financier_report_needs_record_access_and_skips_the_archive(): void
    {
        $financier = Financier::create(['financier_number' => '987650', 'name' => 'ممول التقرير']);
        $this->makeRecord(['financier_number' => '987650', 'name' => 'حالة حالية']);
        $this->makeRecord(['financier_number' => '987650', 'name' => 'حالة مؤرشفة', 'archived' => 1]);
        $form = ['type' => 'single', 'id' => $financier->id];

        $this->actingAs($this->makeUser(['financiers.print']))->post(route('financiers.print'), $form)->assertForbidden();

        $printed = [];
        PDF::shouldReceive('loadView')->andReturnUsing(function (string $view, array $data) use (&$printed) {
            $printed = collect($data['records'])->pluck('name')->all();

            return new class
            {
                public function stream()
                {
                    return response('pdf');
                }
            };
        });
        $this->actingAs($this->makeUser(['financiers.print', 'records.view']))->post(route('financiers.print'), $form)->assertOk();
        $this->assertSame(['حالة حالية'], $printed);
    }

    // ===== حذف الفرع =====

    public function test_a_branch_with_users_or_records_is_not_deleted(): void
    {
        $admin = $this->makeSuperAdmin();
        [$withRecord, $withUser, $empty] = [$this->branch(), $this->branch(), $this->branch()];
        $record = $this->makeRecord(['branch_id' => $withRecord->id]);
        $member = $this->makeUser([], ['branch_id' => $withUser->id]);

        foreach ([$withRecord, $withUser] as $branch) {
            $this->actingAs($admin)->delete(route('branches.destroy', $branch->id))->assertSessionHas('danger');
            $this->assertNotNull(Branch::find($branch->id));
        }
        $this->actingAs($admin)->delete(route('branches.destroy', $empty->id))->assertSessionHas('success');

        $this->assertNull(Branch::find($empty->id));
        $this->assertSame($withRecord->id, (int) $this->freshRecord($record)->branch_id);
        $this->assertSame($withUser->id, (int) $member->fresh()->branch_id);
    }

    // ===== التصدير =====

    public function test_exported_text_never_becomes_a_formula_and_totals_stay_formulas(): void
    {
        $export = new RecordsExport(collect([['name' => '=HYPERLINK("http://x","اضغط")', 'notes' => '=1+1', 'amount' => 100]]));
        $path = tempnam(sys_get_temp_dir(), 'xlsx');
        file_put_contents($path, Excel::raw($export, ExcelFormat::XLSX));
        $sheet = IOFactory::load($path)->getActiveSheet();
        unlink($path);

        $formulas = [];
        $texts = [];
        foreach ($sheet->getRowIterator() as $row) {
            foreach ($row->getCellIterator() as $cell) {
                if ($cell->getDataType() === DataType::TYPE_FORMULA) {
                    $formulas[] = $cell->getValue();
                } elseif (str_starts_with((string) $cell->getValue(), '=')) {
                    $texts[] = $cell->getValue();
                }
            }
        }

        $this->assertEqualsCanonicalizing(['=HYPERLINK("http://x","اضغط")', '=1+1'], $texts);
        $this->assertNotEmpty($formulas);
        foreach ($formulas as $formula) {
            $this->assertStringStartsWith('=SUM(', $formula);
        }
    }

    // ===== متفرقات =====

    public function test_a_long_organisation_name_is_saved_and_its_log_trimmed(): void
    {
        $user = $this->makeUser(['records.create', 'records.financier-number']);
        $name = str_repeat('م', 250);

        $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => $name, 'financier_number' => '987651'])->assertCreated();

        $this->assertSame(255, mb_strlen(Logs::where('user_id', $user->id)->firstOrFail()->message));
    }

    public function test_active_organisations_come_before_archived_ones(): void
    {
        Financier::create(['financier_number' => '1', 'name' => 'مؤرشفة', 'archive' => 1]);
        Financier::create(['financier_number' => '987652', 'name' => 'فعالة', 'archive' => 0]);

        $archived = $this->ajaxAs($this->makeUser(['records.create', 'records.financier-number']))->get(route('records.organisations.index'))->assertOk()->json('organisations.*.archived');

        $this->assertSame([false, true], array_values(array_unique($archived, SORT_REGULAR)));
    }

    public function test_own_asset_links_carry_a_version(): void
    {
        $this->assertStringContainsString('js/records/form.js?v='.filemtime(public_path('js/records/form.js')), PublicAsset::url('js/records/form.js'));
        $this->actingAs($this->makeSuperAdmin())->get(route('records.index'))->assertOk()->assertSee('js/records/form.js?v=', false);
    }
}
