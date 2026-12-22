<?php

namespace Tests\Feature;

use App\Models\ColumnProfile;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Support\RecordRules;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** الموجة 0-ب: القاعدة، الموديلات، قواعد التحقق، الصلاحيات، المسارات والواجهة. */
class Phase1FoundationTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    public function test_the_new_tables_and_columns_exist(): void
    {
        $this->assertTrue(Schema::hasColumns('doctors', ['name', 'name_normalized', 'aliases', 'created_by']));
        $this->assertTrue(Schema::hasColumns('records', ['nomination_source', 'done_at', 'done_by', 'consent_path', 'consent_name', 'consent_uploaded_at', 'consent_uploaded_by']));
    }

    public function test_column_profile_migration_appends_the_new_keys_once_and_changes_nothing_else(): void
    {
        $id = DB::table('column_profiles')->insertGetId(['name' => 'قديم للاختبار', 'columns' => json_encode(['date', 'notes']), 'restricted' => 1, 'created_at' => '2025-01-01 00:00:00', 'updated_at' => '2025-01-01 00:00:00']);
        $migration = require database_path('migrations/2026_11_30_000002_add_phase1_columns_to_column_profiles.php');

        $migration->up();
        $migration->up();

        $row = DB::table('column_profiles')->find($id);
        $this->assertSame(['date', 'notes', 'nomination_source', 'consent'], json_decode($row->columns, true));
        $this->assertSame(['قديم للاختبار', 1, '2025-01-01 00:00:00'], [$row->name, (int) $row->restricted, (string) $row->updated_at]);
    }

    public function test_branch_users_never_get_the_consent_column_or_its_data(): void
    {
        $branch = $this->branch();
        $profile = ColumnProfile::create(['name' => 'فرع مع الإقرار', 'columns' => ['consent', 'nomination_source', 'amount'], 'restricted' => true]);
        $user = $this->makeUser(['records.view', 'records.consent'], ['branch_id' => $branch->id, 'column_profile_id' => $profile->id]);
        $record = $this->fullRecord(['done' => 0, 'branch_id' => $branch->id, 'consent_path' => 'consents/x.pdf', 'consent_name' => 'إقرار.pdf']);

        $this->assertSame(['name', 'nomination_source'], $user->allowedRecordColumns());
        $this->assertFalse(Record::userCanViewConsent($user));
        $this->assertSame(['consent' => null, 'consent_url' => null, 'consent_upload_url' => null, 'has_exit_file' => null, 'files_count' => null, 'files_url' => null], $record->consentRowData($user));

        $json = $this->ajaxAs($user)->get(route('records.index', ['draw' => 1]))->assertOk()->json('data.0');
        $this->assertNull($json['consent_name']);
        $this->assertNull($json['consent_path']);
        $this->assertStringNotContainsString('x.pdf', json_encode($json));
    }

    public function test_the_consent_path_is_never_serialised_and_deleting_the_record_deletes_the_file(): void
    {
        Storage::fake(Record::CONSENT_DISK);
        Storage::disk(Record::CONSENT_DISK)->put('consents/old.pdf', 'old');
        Storage::disk(Record::CONSENT_DISK)->put('consents/new.pdf', 'new');
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord();
        $this->actingAs($admin);

        $record->replaceConsent('consents/old.pdf', 'قديم.pdf', $admin->id);
        $record->replaceConsent('consents/new.pdf', 'جديد.pdf', $admin->id);
        Storage::disk(Record::CONSENT_DISK)->assertMissing('consents/old.pdf');
        $this->assertSame('مرفوع', $this->freshRecord($record)->consent_label);
        $this->assertArrayNotHasKey('consent_path', $this->freshRecord($record)->toArray());
        $this->assertSame(route('records.consent.show', $record->id), $record->consentRowData($admin)['consent_url']);
        $this->ajaxAs($admin)->get(route('records.edit', $record->id))->assertOk()->assertJsonMissingPath('consent_path')
            ->assertJson(['consent' => 'مرفوع', 'consent_url' => route('records.consent.show', $record->id)]);

        $this->ajaxAs($admin)->delete(route('records.destroy', $record->id))->assertOk();
        Storage::disk(Record::CONSENT_DISK)->assertMissing('consents/new.pdf');
    }

    public function test_doctor_names_are_normalised_found_by_alias_and_merged_without_touching_records(): void
    {
        $this->assertSame(Doctor::normalize('أكرم أبو زعيتر'), Doctor::normalize('  د.  اكرم   ابو زعيتر '));
        $this->assertSame(Doctor::normalize('محمد'), Doctor::normalize('الدكتور محمد'));
        $this->assertSame('داود نصار', Doctor::cleanName('داود نصار'));
        $this->assertSame('عوض حسان', Doctor::cleanName('د/ عوض  حسان'));
        $this->assertNull(Doctor::findOrCreateByName('  '));

        $doctor = Doctor::findOrCreateByName('د اختبار أبو حسان');
        $this->assertSame('اختبار أبو حسان', $doctor->name);
        $this->assertSame($doctor->id, Doctor::findOrCreateByName('دكتور اختبار ابو حسان')->id);

        $variant = Doctor::findOrCreateByName('اختبار حسان');
        $record = $this->fullRecord(['doctor' => 'د اختبار حسان']);
        $this->fullRecord(['doctor' => 'اختبار ابو حسان']);
        $variant->mergeInto($doctor);

        $this->assertNull(Doctor::find($variant->id));
        $this->assertSame($doctor->id, Doctor::findByName('اختبار حسان')->id);
        $this->assertSame('اختبار أبو حسان', Doctor::canonicalName('د. اختبار حسان'));
        $this->assertSame(2, Doctor::usageCounts()[$doctor->id]);
        $this->assertRecordHas($record, ['doctor' => 'د اختبار حسان']);
    }

    public function test_financier_suggested_number_covers_financiers_and_records(): void
    {
        $this->makeRecord(['financier_number' => '7000']);
        $this->makeRecord(['financier_number' => 'نص']);
        $this->assertSame(7001, Financier::suggestedNumber());
        $this->assertSame(1, Financier::recordsCountFor(7000));

        // بدون تمرير archive (العمود إلزامي في القاعدة)
        $financier = Financier::create(['financier_number' => 8000, 'name' => 'مؤسسة']);
        $this->assertSame(8001, Financier::suggestedNumber());
        $this->assertTrue(Financier::numberExists('8000'));
        $this->assertFalse($financier->isNumberLocked());
        $this->makeRecord(['financier_number' => '8000']);
        $this->assertTrue($financier->isNumberLocked());
    }

    public function test_record_rules_are_strict_for_new_records_and_lenient_for_legacy_ones(): void
    {
        $branchId = $this->branch()->id;
        $valid = [
            'date' => '2026-01-01', 'name' => 'اسم', 'patient_ID' => '123456789', 'age' => '30', 'phone_number1' => '0591234567',
            'operation' => 'عملية', 'doctor' => 'طبيب', 'amount' => '100', 'branch_id' => $branchId, 'address' => 'ع', 'displacement_address' => 'س',
            'displacement_status' => 'resident_safe', 'income_status' => 'unemployed', 'family_burden' => 'none', 'nomination_source' => 'yafa_secretariat',
        ];
        $errors = fn (array $data, array $rules) => Validator::make($data, $rules, RecordRules::messages(), RecordRules::attributes())->errors()->keys();

        $this->assertSame([], $errors($valid, RecordRules::forNew()));
        $this->assertEqualsCanonicalizing(RecordRules::REQUIRED, $errors([], RecordRules::forNew()));
        $this->assertEqualsCanonicalizing(['patient_ID', 'phone_number1', 'phone_number2'], $errors(['patient_ID' => '12345', 'phone_number1' => '0691234567', 'phone_number2' => '059'] + $valid, RecordRules::forNew()));
        $this->assertSame(['financier_number'], $errors(['nomination_source' => 'institution'] + $valid, RecordRules::forNew()));

        $legacy = $this->fullRecord();
        $this->assertEquals(RecordRules::forLegacy(), RecordRules::for($legacy));
        $this->assertArrayHasKey('branch_id', RecordRules::for($this->makeRecord()));
        $this->assertContains('required', RecordRules::for(null)['branch_id']);
    }

    public function test_family_burden_none_is_accepted_by_the_current_form(): void
    {
        $record = $this->fullRecord();

        $this->updateRecord($this->makeSuperAdmin(), $record, $this->requiredPayload(['family_burden' => 'none']))->assertOk();

        $this->assertSame('لا يوجد عبء خاص', $this->freshRecord($record)->family_burden_label);
    }

    public function test_new_abilities_resolve_through_policies(): void
    {
        $abilities = ['records.done', 'records.consent', 'records.statistics', 'doctors.view', 'doctors.create', 'doctors.update', 'doctors.delete'];
        $this->assertSame([], array_diff($abilities, User::definedAbilities()));

        $none = $this->makeUser();
        $all = $this->makeUser($abilities);
        foreach (['done', 'consent', 'statistics'] as $ability) {
            $this->assertTrue($all->can($ability, Record::class), $ability);
            $this->assertFalse($none->can($ability, Record::class), $ability);
        }
        foreach (['view', 'create', 'update', 'delete'] as $ability) {
            $this->assertTrue($all->can($ability, Doctor::class), $ability);
            $this->assertFalse($none->can($ability, Doctor::class), $ability);
        }
    }

    public function test_each_records_page_keeps_its_controls_and_scripts(): void
    {
        $admin = $this->makeSuperAdmin();

        $index = $this->actingAs($admin)->get(route('records.index'))->assertOk()->getContent();
        foreach (['id="createNew"', 'id="editForm"', 'id="records-table"', 'id="printReport"', 'id="exportExcelForm"', 'js/records/core.js', 'js/records/table.js', 'js/records/form.js'] as $part) {
            $this->assertStringContainsString($part, $index, $part);
        }
        $archived = $this->actingAs($admin)->get(route('records.archived'))->assertOk()->getContent();
        $this->assertStringNotContainsString('id="createNew"', $archived);

        $config = $this->pageConfig($admin, route('records.archived'));
        $this->assertSame(1, $config['archived']);
        $this->assertSame(route('records.archived'), $config['urls']['index']);
        $this->assertArrayNotHasKey('allowedColumns', $config);

        $branchUser = $this->makeUser(['records.view'], ['branch_id' => $this->branch()->id]);
        $config = $this->pageConfig($branchUser, route('records.index'));
        $this->assertTrue($config['isBranchUser']);
        $this->assertSame($branchUser->allowedRecordColumns(), $config['allowedColumns']);
        foreach (['update', 'delete', 'archived', 'management', 'done'] as $ability) {
            $this->assertFalse($config['can'][$ability], $ability);
        }

        // رأس الجدول وذيله بنفس عدد الخلايا
        $table = substr($index, strpos($index, 'id="records-table"'), strpos($index, '</table>') - strpos($index, 'id="records-table"'));
        [$head, $foot] = explode('<tfoot>', $table);
        $this->assertSame(substr_count($head, '<th>') + substr_count($head, '<th '), substr_count($foot, '<td'));
    }

    public function test_focus_shows_a_single_record_within_the_page_and_branch(): void
    {
        $branch = $this->branch();
        $mine = $this->fullRecord(['done' => 0, 'branch_id' => $branch->id]);
        $other = $this->fullRecord(['done' => 0]);
        $admin = $this->makeSuperAdmin();

        $this->ajaxAs($admin)->get(route('records.index', ['draw' => 1, 'focus' => $other->id]))->assertOk()
            ->assertJsonPath('count', 1)->assertJsonPath('data.0.id', $other->id);
        $this->ajaxAs($admin)->get(route('records.archived', ['draw' => 1, 'focus' => $other->id]))->assertOk()->assertJsonPath('count', 0);

        $branchUser = $this->makeUser(['records.view'], ['branch_id' => $branch->id]);
        $this->ajaxAs($branchUser)->get(route('records.index', ['draw' => 1, 'focus' => $other->id]))->assertOk()->assertJsonPath('count', 0);
        $this->ajaxAs($branchUser)->get(route('records.index', ['draw' => 1, 'focus' => $mine->id]))->assertOk()->assertJsonPath('count', 1);
    }

    public function test_opening_the_edit_url_directly_redirects_to_the_table(): void
    {
        $record = $this->fullRecord();

        foreach ([$this->makeSuperAdmin(), $this->makeUser(['records.update'])] as $user) {
            $this->actingAs($user)->get(route('records.edit', $record->id))->assertRedirect(route('records.index'));
        }
    }

    public function test_branches_and_column_profiles_show_still_redirects(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $this->get(route('branches.show', $this->branch()->id))->assertRedirect(route('branches.index'));
        $this->get(route('column-profiles.show', $this->restrictedProfile(['notes'])->id))->assertRedirect(route('column-profiles.index'));
    }
}
