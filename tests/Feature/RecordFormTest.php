<?php

namespace Tests\Feature;

use App\Http\Controllers\RecordFormController;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Services\RecordWorkflow;
use App\Support\RecordRules;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** خطة 1.4 و1.5 و2.3: الإجبارية، القديم كما هو، الأطباء من النموذج، جهة الترشيح والمؤسسة. */
class RecordFormTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    // ===== السجل الجديد =====

    public function test_a_new_record_is_not_saved_without_every_required_field_and_each_gets_an_arabic_message(): void
    {
        $count = Record::count();

        $response = $this->store([])->assertStatus(422)->assertJsonValidationErrors(RecordRules::REQUIRED);

        $this->assertEqualsCanonicalizing(RecordRules::REQUIRED, array_keys($response->json('errors')));
        $this->assertSame('حقل «العنوان السابق» مطلوب', $response->json('errors.displacement_address.0'));
        $this->assertSame($count, Record::count());
    }

    public function test_a_new_record_needs_a_nine_digit_id_and_a_05_mobile(): void
    {
        $response = $this->store($this->strictPayload(['patient_ID' => '12345678', 'phone_number1' => '0491234567', 'phone_number2' => '05912345', 'age' => 'x', 'amount' => '-1']))
            ->assertStatus(422)->assertJsonValidationErrors(['patient_ID', 'phone_number1', 'phone_number2', 'age', 'amount']);

        $this->assertSame('رقم الهوية 9 أرقام', $response->json('errors.patient_ID.0'));
        $this->assertSame('رقم الجوال 10 أرقام تبدأ بـ05', $response->json('errors.phone_number2.0'));
    }

    public function test_too_long_or_too_large_values_are_refused_in_arabic_instead_of_failing(): void
    {
        $response = $this->store($this->strictPayload(['name' => str_repeat('م', 256), 'amount' => '1000', 'bed' => '99999999999']))
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'bed']);

        $this->assertStringContainsString('اسم المريض', $response->json('errors.name.0'));
    }

    public function test_a_complete_new_record_is_saved_in_new_without_the_optional_fields(): void
    {
        $this->store($this->strictPayload(['name' => 'مكتمل', 'family_burden' => 'none', 'done' => '0', 'eligible' => '1']))
            ->assertOk()->assertJson(['stage' => 'new']);

        $record = Record::where('name', 'مكتمل')->firstOrFail();
        $this->assertNull($record->phone_number2);
        $this->assertNull($record->financier_number);
        $this->assertNull($record->eligible);
        $this->assertSame('yafa_secretariat', $record->nomination_source);
    }

    public function test_create_defaults_the_source_to_the_secretariat_and_a_legacy_record_gets_none(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->ajaxAs($admin)->get(route('records.create'))->assertOk()->assertJson(['nomination_source' => 'yafa_secretariat', 'date' => now()->format('Y-m-d')]);

        $legacy = $this->fullRecord(['done' => 0]);
        $this->ajaxAs($admin)->get(route('records.edit', $legacy->id))->assertOk()
            ->assertJson(['nomination_source' => null, 'workflow' => ['legacy' => true, 'branch_locked' => false]]);
    }

    // ===== الطبيب =====

    public function test_a_new_doctor_name_joins_the_list_once_and_the_record_keeps_the_typed_text(): void
    {
        $before = Doctor::count();

        $this->store($this->strictPayload(['name' => 'أول', 'doctor' => 'د. اختبار  أبو النموذج']))->assertOk();
        $this->store($this->strictPayload(['name' => 'ثاني', 'doctor' => 'اختبار ابو النموذج']))->assertOk();

        $this->assertSame($before + 1, Doctor::count());
        $this->assertSame('اختبار أبو النموذج', Doctor::findByName('اختبار ابو النموذج')->name);
        $this->assertSame('د. اختبار  أبو النموذج', Record::where('name', 'أول')->firstOrFail()->doctor);
        $this->assertSame('اختبار ابو النموذج', Record::where('name', 'ثاني')->firstOrFail()->doctor);
    }

    public function test_a_refused_save_adds_no_doctor(): void
    {
        $before = Doctor::count();

        $this->store($this->strictPayload(['doctor' => 'طبيب مرفوض', 'address' => '']))->assertStatus(422);

        $this->assertSame($before, Doctor::count());
    }

    public function test_editing_keeps_the_existing_doctor_text_exactly_and_adds_it_only_when_changed(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord(['doctor' => ' د  اختبار قديم ', 'notes' => "سطر\r\nثان"]);
        $before = Doctor::count();

        $payload = $this->modalPayload($admin, $record);
        // حقل النص في المتصفح يحذف فواصل الأسطر
        $this->updateRecord($admin, $record, ['notes' => 'سطرثان', 'name' => 'اسم آخر'] + $payload)->assertOk();

        $this->assertRecordHas($record, ['doctor' => ' د  اختبار قديم ', 'notes' => "سطر\r\nثان", 'name' => 'اسم آخر']);
        $this->assertSame($before, Doctor::count());

        $this->updateRecord($admin, $record, ['doctor' => 'اختبار طبيب بديل'] + $payload)->assertOk();
        $this->assertSame($before + 1, Doctor::count());
        $this->assertNotNull(Doctor::findByName('اختبار طبيب بديل'));
    }

    public function test_doctor_options_list_names_and_aliases_for_those_who_enter_records(): void
    {
        Doctor::create(['name' => 'اختبار خيارات', 'aliases' => ['اختبار خيار']]);

        foreach (['records.create', 'records.update'] as $ability) {
            $doctors = $this->ajaxAs($this->makeUser([$ability]))->get(route('records.doctorOptions'))->assertOk()->json('doctors');
            $this->assertContains(['name' => 'اختبار خيارات', 'aliases' => ['اختبار خيار']], $doctors);
        }

        $this->ajaxAs($this->makeUser(['records.view']))->get(route('records.doctorOptions'))->assertForbidden();
        $this->ajaxAs($this->makeUser(['records.update'], ['branch_id' => $this->branch()->id]))->get(route('records.doctorOptions'))->assertForbidden();
        $restricted = $this->makeUser(['records.update'], ['column_profile_id' => $this->restrictedProfile(['notes'])->id]);
        $this->ajaxAs($restricted)->get(route('records.doctorOptions'))->assertForbidden();
    }

    // ===== السجل القديم =====

    public function test_an_incomplete_legacy_record_is_saved_exactly_as_it_is(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord([
            'age' => '6m', 'patient_ID' => null, 'phone_number1' => null, 'phone_number2' => '059', 'operation' => null,
            'doctor' => null, 'amount' => null, 'address' => null, 'displacement_address' => null, 'family_burden' => null,
        ]);
        $before = $this->snapshot($record);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record))->assertOk();
        $this->assertSame($before, $this->snapshot($record));

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['notes' => 'تعديل']))->assertOk();
        $this->assertRecordHas($record, ['notes' => 'تعديل', 'age' => '6m', 'nomination_source' => null, 'phone_number1' => null]);
    }

    public function test_a_legacy_record_still_refuses_what_today_refuses_on_changed_fields(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord(['done' => 0]);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['name' => '', 'age' => '500', 'patient_ID' => 'abc']))
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'age', 'patient_ID'])->assertJsonMissingValidationErrors(['branch_id', 'phone_number1']);

        // صيغة الجوال والهوية الجديدة لا تُفرض على القديم
        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['phone_number1' => '2599', 'patient_ID' => '12']))->assertOk();
        $this->assertRecordHas($record, ['phone_number1' => '2599', 'patient_ID' => '12']);
    }

    public function test_choosing_a_source_for_a_legacy_record_applies_the_new_rules(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord(['done' => 0, 'address' => null]);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['nomination_source' => 'yafa_secretariat']))
            ->assertStatus(422)->assertJsonValidationErrors(['branch_id', 'address']);
        $this->assertRecordHas($record, ['nomination_source' => null]);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['nomination_source' => 'yafa_secretariat', 'address' => 'ع', 'branch_id' => (string) $this->branch()->id]))->assertOk();
        $this->assertRecordHas($record, ['nomination_source' => 'yafa_secretariat', 'address' => 'ع']);
    }

    // ===== تعديل السجل الجديد =====

    public function test_a_new_record_cannot_be_edited_into_an_incomplete_one(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->makeRecord(['branch_id' => $this->branch()->id]);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['address' => '', 'patient_ID' => '5', 'nomination_source' => '']))
            ->assertStatus(422)->assertJsonValidationErrors(['address', 'patient_ID'])->assertJsonMissingValidationErrors('nomination_source');

        // طلب جزئي على سجل مكتمل يُقبل
        $this->updateRecord($admin, $record, ['notes' => 'جزئي'])->assertOk();
        $this->assertRecordHas($record, ['notes' => 'جزئي', 'address' => $record->address]);

        $incomplete = $this->makeRecord();
        $this->updateRecord($admin, $incomplete, ['notes' => 'بلا فرع'])->assertStatus(422)->assertJsonValidationErrors('branch_id');
    }

    public function test_a_restricted_user_is_held_to_the_columns_he_can_write_only(): void
    {
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $this->restrictedProfile(['notes', 'address'])->id]);
        $record = $this->makeRecord(['patient_ID' => null, 'phone_number1' => null]);

        $this->updateRecord($user, $record, ['name' => $record->name, 'notes' => 'ن', 'address' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('address')->assertJsonMissingValidationErrors(['patient_ID', 'branch_id']);
        $this->updateRecord($user, $record, ['name' => $record->name, 'notes' => 'ن', 'address' => 'ع'])->assertOk();
    }

    public function test_the_branch_is_locked_after_a_decision_and_an_empty_locked_branch_is_not_required(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->makeRecord(['management_status' => 'approved']);

        $this->ajaxAs($admin)->get(route('records.edit', $record->id))->assertJson(['workflow' => ['branch_locked' => true, 'legacy' => false]]);
        $this->updateRecord($admin, $record, ['notes' => 'تعديل'])->assertOk();

        $decided = $this->makeRecord(['branch_id' => $this->branch()->id, 'management_status' => 'approved']);
        $this->updateRecord($admin, $decided, $this->modalPayload($admin, $decided, ['branch_id' => (string) $this->branch()->id]))
            ->assertStatus(422)->assertJsonValidationErrors(['branch_id' => RecordWorkflow::REASON_BRANCH_LOCKED]);
    }

    public function test_the_branch_user_decides_from_the_form_and_a_refusal_needs_notes(): void
    {
        $branch = $this->branch();
        $user = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $branch->id]);
        $record = $this->makeRecord(['branch_id' => $branch->id, 'address' => null]);

        $this->ajaxAs($user)->get(route('records.edit', $record->id))->assertOk()->assertJson(['workflow' => ['reply_block' => null]]);
        $this->updateRecord($user, $record, ['eligible' => '0', 'branch_notes' => ''])
            ->assertStatus(422)->assertJsonValidationErrors(['branch_notes' => RecordWorkflow::REASON_REJECTION_NEEDS_REASON]);
        // رد المكتب لا يتعلق بنواقص السجل
        $this->updateRecord($user, $record, ['eligible' => '1', 'branch_notes' => ''])->assertOk()->assertJson(['stage' => 'nomination', 'moved' => true]);
    }

    // ===== جهة الترشيح والمؤسسة =====

    public function test_an_institution_record_needs_a_financier_from_the_list(): void
    {
        $payload = $this->strictPayload(['name' => 'من مؤسسة', 'nomination_source' => 'institution']);

        $this->store($payload)->assertStatus(422)->assertJsonValidationErrors('financier_number');
        $this->store(['financier_number' => '990001'] + $payload)
            ->assertStatus(422)->assertJsonValidationErrors(['financier_number' => RecordFormController::REASON_UNKNOWN_ORGANISATION]);

        Financier::create(['financier_number' => '990001', 'name' => 'مؤسسة الاختبار']);
        $this->store(['financier_number' => '990001'] + $payload)->assertOk();
        $this->assertSame('institution', Record::where('name', 'من مؤسسة')->firstOrFail()->nomination_source);
    }

    public function test_an_existing_institution_record_is_checked_only_when_its_organisation_changes(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->makeRecord(['branch_id' => $this->branch()->id, 'nomination_source' => 'institution', 'financier_number' => '990002']);

        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['notes' => 'ن']))->assertOk();
        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['financier_number' => '990003']))
            ->assertStatus(422)->assertJsonValidationErrors('financier_number');
        $this->updateRecord($admin, $record, $this->modalPayload($admin, $record, ['financier_number' => '']))
            ->assertStatus(422)->assertJsonValidationErrors('financier_number');
        $this->assertRecordHas($record, ['financier_number' => '990002']);
    }

    public function test_only_the_financier_number_ability_writes_the_number(): void
    {
        Financier::create(['financier_number' => '990030', 'name' => 'ممول']);
        $record = $this->fullRecord(['financier_number' => '123456']);
        $without = $this->makeUser(self::EDIT_ABILITIES);
        $without->roles()->where('role_name', 'records.financier-number')->delete();
        $without = $without->fresh();

        $this->updateRecord($without, $record, ['financier_number' => '990030', 'notes' => 'تعديل'])->assertOk();
        $this->assertRecordHas($record, ['financier_number' => '123456', 'notes' => 'تعديل']);

        $with = $this->makeUser([...self::EDIT_ABILITIES, 'records.financier-number']);
        $this->updateRecord($with, $record, ['financier_number' => '990030'])->assertOk();
        $this->assertRecordHas($record, ['financier_number' => '990030']);
    }

    public function test_a_changed_number_must_belong_to_a_financier_on_old_records_too(): void
    {
        $admin = $this->makeSuperAdmin();
        $record = $this->fullRecord(['financier_number' => '123456']);

        // رقم قديم بلا ممول لا يمنع الحفظ ما دام لم يتغير
        $this->updateRecord($admin, $record, ['financier_number' => '123456', 'notes' => 'تعديل'])->assertOk();
        $this->updateRecord($admin, $record, ['financier_number' => '654321'])
            ->assertStatus(422)->assertJsonValidationErrors(['financier_number' => RecordFormController::REASON_UNKNOWN_ORGANISATION]);
        $this->assertRecordHas($record, ['financier_number' => '123456']);
        $this->updateRecord($admin, $record, ['financier_number' => ''])->assertOk();
        $this->assertRecordHas($record, ['financier_number' => null]);
    }

    public function test_a_hand_typed_external_number_stays_below_the_association_range(): void
    {
        $this->ajaxAs($this->makeSuperAdmin())->post(route('records.organisations.store'), ['name' => 'خارجية', 'financier_number' => (string) Financier::ASSOCIATION_FLOOR])
            ->assertStatus(422)->assertJsonValidationErrors('financier_number');
    }

    public function test_a_user_without_the_financier_number_column_cannot_choose_an_institution(): void
    {
        // كل الأعمدة الإجبارية ظاهرة، وعمود «رقم الممول» وحده محجوب
        $columns = ['date', 'patient_ID', 'age', 'phone_number1', 'operation', 'doctor', 'amount', 'branch_name', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'nomination_source'];
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $this->restrictedProfile($columns)->id]);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'مقيد', 'nomination_source' => 'institution']))
            ->assertStatus(422)->assertJsonValidationErrors(['nomination_source' => RecordFormController::REASON_ORGANISATION_NEEDS_NUMBER]);
    }

    public function test_an_organisation_is_added_from_the_form_with_a_warning_for_numbers_used_by_records(): void
    {
        $user = $this->makeUser(['records.view', 'records.create', 'records.financier-number']);
        $record = $this->fullRecord(['financier_number' => '990010']);
        $this->fullRecord(['financier_number' => '990010']);
        $before = $this->snapshot($record);

        $this->ajaxAs($user)->get(route('records.organisations.checkNumber'))->assertOk()
            ->assertJson(['suggested' => Financier::suggestedNumber(), 'number' => null, 'records_count' => 0]);
        $this->ajaxAs($user)->get(route('records.organisations.checkNumber', ['number' => '990010']))->assertOk()
            ->assertJson(['exists' => false, 'records_count' => 2]);

        $data = ['name' => '  مؤسسة   النور للاختبار ', 'financier_number' => '990010'];
        $this->ajaxAs($user)->post(route('records.organisations.store'), $data)->assertStatus(422)
            ->assertJson(['needs_confirmation' => true, 'records_count' => 2])->assertJsonValidationErrors('financier_number');
        $this->assertFalse(Financier::numberExists('990010'));

        $this->ajaxAs($user)->post(route('records.organisations.store'), $data + ['confirmed' => '1'])->assertCreated()
            ->assertJson(['organisation' => ['number' => '990010', 'name' => 'مؤسسة النور للاختبار']]);
        $this->assertSame(0, (int) Financier::where('financier_number', '990010')->firstOrFail()->archive);
        $this->assertTrue(Logs::where('user_id', $user->id)->where('message', 'like', '%مؤسسة النور للاختبار%')->exists());
        $this->assertSame($before, $this->snapshot($record));

        $this->ajaxAs($user)->get(route('records.organisations.checkNumber', ['number' => '990010']))
            ->assertJson(['exists' => true, 'name' => 'مؤسسة النور للاختبار', 'records_count' => 0]);
        $this->assertContains(['number' => '990010', 'name' => 'مؤسسة النور للاختبار', 'archived' => false],
            $this->ajaxAs($user)->get(route('records.organisations.index'))->assertOk()->json('organisations'));

        // الرقم المستخدم لممول، والاسم الموجود بكتابة أخرى
        $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => 'أخرى', 'financier_number' => '990010', 'confirmed' => '1'])
            ->assertStatus(422)->assertJsonValidationErrors('financier_number');
        $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => 'موسسه النور للاختبار', 'financier_number' => '990011'])->assertCreated();
        $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => 'مؤسسه النور للاختبار', 'financier_number' => '990012'])
            ->assertStatus(422)->assertJsonValidationErrors('name');
        $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => '', 'financier_number' => 'x'])
            ->assertStatus(422)->assertJsonValidationErrors(['name', 'financier_number']);
    }

    public function test_organisation_endpoints_follow_abilities_branch_and_columns(): void
    {
        Financier::create(['financier_number' => '990020', 'name' => 'مؤسسة محجوبة']);
        $branchUser = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $this->branch()->id]);
        $noColumn = $this->makeUser(['records.create', 'records.financier-number'], ['column_profile_id' => $this->restrictedProfile(['notes'])->id]);
        $noName = $this->makeUser(['records.create', 'records.financier-number'], ['column_profile_id' => $this->restrictedProfile(['financier_number'])->id]);

        $noAbility = $this->makeUser(['records.create', 'records.update']);
        foreach ([$this->makeUser(['records.view', 'financiers.view']), $branchUser, $noColumn, $noAbility] as $user) {
            $this->ajaxAs($user)->get(route('records.organisations.index'))->assertForbidden();
            $this->ajaxAs($user)->get(route('records.organisations.checkNumber'))->assertForbidden();
            $this->ajaxAs($user)->post(route('records.organisations.store'), ['name' => 'م', 'financier_number' => '990021'])->assertForbidden();
        }

        $json = $this->ajaxAs($noName)->get(route('records.organisations.index'))->assertOk()->json();
        $this->assertStringNotContainsString('مؤسسة محجوبة', json_encode($json, JSON_UNESCAPED_UNICODE));
        $this->ajaxAs($noName)->get(route('records.organisations.checkNumber', ['number' => '990020']))->assertJson(['exists' => true, 'name' => null]);
        $this->ajaxAs($noName)->post(route('records.organisations.store'), ['name' => 'م', 'financier_number' => '990021'])->assertForbidden();
    }

    // ===== الهوية المكررة =====

    public function test_duplicate_check_shows_previous_records_without_blocking(): void
    {
        $branch = $this->branch();
        $first = $this->fullRecord(['patient_ID' => '900000001', 'done' => 0, 'date' => '2024-01-01', 'branch_id' => $branch->id]);
        $second = $this->fullRecord(['patient_ID' => '900000001', 'date' => '2025-01-01', 'operation' => 'ثانية']);
        $admin = $this->makeSuperAdmin();

        $json = $this->duplicates($admin, '900000001')->assertOk()->assertJson(['total' => 2, 'hidden_archived' => 0])->json('records');
        $this->assertSame([$second->id, $first->id], array_column($json, 'id'));
        $this->assertSame(['id' => $first->id, 'name' => $first->name, 'date' => '2024-01-01', 'operation' => 'عملية قديمة', 'doctor' => 'طبيب قديم', 'branch_name' => $branch->name, 'stage_label' => 'جديد', 'url' => route('records.index', ['focus' => $first->id])], $json[1]);

        $this->duplicates($admin, '900000001', $second->id)->assertJson(['total' => 1]);
        $this->duplicates($admin, '900000002')->assertJson(['total' => 0, 'records' => []]);

        // لا منع: الحفظ برقم مكرر مقبول
        $this->store($this->strictPayload(['patient_ID' => '900000001']))->assertOk();
    }

    public function test_duplicate_check_respects_branch_archive_and_column_restrictions(): void
    {
        $branch = $this->branch();
        $mine = $this->fullRecord(['patient_ID' => '900000003', 'done' => 0, 'branch_id' => $branch->id]);
        $this->fullRecord(['patient_ID' => '900000003', 'archived' => 1, 'operation' => 'مؤرشفة سرية']);

        $branchUser = $this->makeUser(['records.view', 'records.update', 'records.archive'], ['branch_id' => $branch->id]);
        $this->duplicates($branchUser, '900000003')->assertOk()->assertJson(['total' => 1])->assertJsonPath('records.0.id', $mine->id);

        $noArchive = $this->makeUser(['records.view', 'records.create']);
        $response = $this->duplicates($noArchive, '900000003')->assertOk()->assertJson(['total' => 2, 'hidden_archived' => 1])->assertJsonCount(1, 'records');
        $this->assertStringNotContainsString('مؤرشفة سرية', json_encode($response->json(), JSON_UNESCAPED_UNICODE));

        $restricted = $this->makeUser(['records.create'], ['column_profile_id' => $this->restrictedProfile(['patient_ID', 'operation'])->id]);
        $row = $this->duplicates($restricted, '900000003')->assertOk()->json('records.0');
        $this->assertSame(['id', 'name', 'operation', 'stage_label', 'url'], array_keys($row));
        $this->assertNull($row['url']);

        $noId = $this->makeUser(['records.create'], ['column_profile_id' => $this->restrictedProfile(['operation'])->id]);
        $this->duplicates($noId, '900000003')->assertForbidden();
        $this->duplicates($this->makeUser(['records.view']), '900000003')->assertForbidden();
    }

    // ===== النموذج =====

    public function test_the_form_ends_with_the_nomination_source_and_ships_its_assets(): void
    {
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('records.index'))->assertOk()->getContent();
        $form = substr($html, strpos($html, 'id="editForm"'));

        foreach (['id="doctor"', 'id="nomination_source"', 'id="org_picker"', 'id="orgAdd"', 'id="duplicateConfirm"', 'js/records/form.js', 'css/records-form.css'] as $part) {
            $this->assertStringContainsString($part, $html, $part);
        }
        $this->assertGreaterThan(strpos($form, 'id="branch_id"'), strpos($form, 'id="nomination_source"'));
        $this->assertStringNotContainsString('id="doctors_list"', $html);

        $branchUser = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $this->branch()->id]);
        $html = $this->actingAs($branchUser)->get(route('records.index'))->assertOk()->getContent();
        $form = substr($html, strpos($html, 'id="editForm"'));
        $this->assertLessThan(strpos($form, 'id="name"'), strpos($form, 'id="eligible"'), 'قرار المكتب أول النموذج');
        $this->assertStringNotContainsString('id="org_picker"', $html);
        $this->assertStringNotContainsString('id="branch_id"', $html);
    }

    // ===== أدوات =====

    private function store(array $data): TestResponse
    {
        return $this->ajaxAs($this->makeSuperAdmin())->post(route('records.store'), $data);
    }

    private function duplicates($user, string $id, ?int $ignore = null): TestResponse
    {
        return $this->ajaxAs($user)->get(route('records.checkDuplicate', ['patient_ID' => $id, 'ignore' => $ignore]));
    }
}
