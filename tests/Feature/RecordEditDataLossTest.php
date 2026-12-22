<?php

namespace Tests\Feature;

use App\Models\Record;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** 0-أ.2: لا قيمة تُمسح عند التعديل إلا إذا أرسلها من يملك تعديلها. */
class RecordEditDataLossTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    public function test_update_never_takes_user_id_or_user_name_from_the_request(): void
    {
        $creator = $this->makeUser();
        $editor = $this->makeUser([...self::EDIT_ABILITIES, 'records.financial']);
        $record = $this->fullRecord(['user_id' => $creator->id, 'user_name' => $creator->name]);

        // ما ترسله نافذة التعديل القديمة: الحقلان فارغان
        $this->updateRecord($editor, $record, $this->requiredPayload(['user_id' => '', 'user_name' => '']))->assertOk();
        $this->assertRecordHas($record, ['user_id' => $creator->id, 'user_name' => $creator->name]);

        $this->updateRecord($editor, $record, $this->requiredPayload(['user_id' => $editor->id, 'user_name' => 'منتحل']))->assertOk();
        $this->assertRecordHas($record, ['user_id' => $creator->id, 'user_name' => $creator->name]);
    }

    public function test_store_always_records_the_authenticated_user(): void
    {
        $user = $this->makeUser(self::EDIT_ABILITIES);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'مريض الإضافة', 'user_id' => '', 'user_name' => 'منتحل']))->assertOk();

        $record = Record::where('name', 'مريض الإضافة')->firstOrFail();
        $this->assertSame($user->id, (int) $record->user_id);
        $this->assertSame($user->name, $record->user_name);
    }

    public function test_update_without_financial_ability_keeps_financial_values(): void
    {
        $user = $this->makeUser(self::EDIT_ABILITIES);
        $record = $this->fullRecord();
        $expected = ['doctor_share' => 400, 'anesthesiologists_share' => 120, 'bed' => 80, 'private' => 50];

        // الحقول المالية غير ظاهرة في النافذة وتُرسل فارغة
        $this->updateRecord($user, $record, $this->requiredPayload(array_fill_keys(self::FINANCIAL, '')))->assertOk();
        $this->assertRecordHas($record, $expected);

        // ولا يغيرها حتى لو أرسل قيماً
        $this->updateRecord($user, $record, $this->requiredPayload(array_fill_keys(self::FINANCIAL, '1')))->assertOk();
        // التكلفة تبقى بسلوكها الحالي
        $this->assertRecordHas($record, $expected + ['amount' => 2000]);
    }

    public function test_store_without_financial_ability_ignores_financial_values(): void
    {
        $user = $this->makeUser(self::EDIT_ABILITIES);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'بلا مالية'] + array_fill_keys(self::FINANCIAL, '9')))->assertOk();

        $record = Record::where('name', 'بلا مالية')->firstOrFail();
        // «خاص» مخفي: لا يُكتب، وقيمته الافتراضية 0
        $this->assertRecordHas($record, array_fill_keys(array_diff(self::FINANCIAL, ['private']), null) + ['private' => 0, 'amount' => 2000]);
    }

    public function test_user_with_financial_ability_and_super_admin_still_change_financial_values(): void
    {
        config(['records.show_private' => true]);
        foreach ([$this->makeUser([...self::EDIT_ABILITIES, 'records.financial']), $this->makeSuperAdmin()] as $user) {
            $record = $this->fullRecord();

            $this->updateRecord($user, $record, $this->requiredPayload(['doctor_share' => '500', 'anesthesiologists_share' => '', 'bed' => '10', 'private' => '20']))->assertOk();

            $this->assertRecordHas($record, ['doctor_share' => 500, 'anesthesiologists_share' => null, 'bed' => 10, 'private' => 20, 'date' => '2025-04-01', 'name' => 'اسم معدل']);
        }
    }

    public function test_restricted_profile_update_keeps_hidden_fields_and_does_not_require_them(): void
    {
        $profile = $this->restrictedProfile(['notes', 'phone_number1']);
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $profile->id]);
        $record = $this->fullRecord();
        $before = $this->snapshot($record, ['name', 'notes', 'phone_number1']);

        // الحقول المخفية غير مرسلة أصلاً (معطلة في النافذة)
        $this->updateRecord($user, $record, ['name' => 'اسم من المقيد', 'notes' => 'ملاحظة معدلة', 'phone_number1' => '0599999999'])->assertOk();

        $this->assertRecordHas($record, ['name' => 'اسم من المقيد', 'notes' => 'ملاحظة معدلة', 'phone_number1' => '0599999999']);
        $this->assertSame($before, $this->snapshot($record, ['name', 'notes', 'phone_number1']));
    }

    public function test_restricted_profile_update_ignores_hidden_fields_sent_blank(): void
    {
        // حتى مع صلاحية المالية: عمود خارج الملف لا يُكتب
        $profile = $this->restrictedProfile(['notes']);
        $user = $this->makeUser([...self::EDIT_ABILITIES, 'records.financial'], ['column_profile_id' => $profile->id]);
        $record = $this->fullRecord(['branch_id' => $this->branch()->id]);
        $before = $this->snapshot($record, ['notes']);
        $hidden = ['done', 'date', 'financier_number', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'notes_2', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id', 'eligible', 'branch_notes'];

        $this->updateRecord($user, $record, ['name' => 'مريض قديم', 'notes' => 'جديدة'] + array_fill_keys($hidden, ''))->assertOk();

        $this->assertRecordHas($record, ['notes' => 'جديدة']);
        $this->assertSame($before, $this->snapshot($record, ['notes']));
    }

    public function test_restricted_profile_still_validates_allowed_fields(): void
    {
        $profile = $this->restrictedProfile(['operation']);
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $profile->id]);
        $record = $this->fullRecord();

        $this->updateRecord($user, $record, ['name' => 'اسم', 'operation' => ''])
            ->assertStatus(422)->assertJsonValidationErrors('operation')->assertJsonMissingValidationErrors(['doctor', 'amount', 'date']);

        $this->assertRecordHas($record, ['operation' => 'عملية قديمة']);
    }

    public function test_restricted_profile_can_add_a_record_with_allowed_fields_only(): void
    {
        // كل الأعمدة الإجبارية ظاهرة (عدا التاريخ)، وعمود «ملاحظات» محجوب
        $profile = $this->restrictedProfile(['patient_ID', 'age', 'phone_number1', 'operation', 'doctor', 'amount', 'branch_name', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden']);
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $profile->id]);

        $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['name' => 'إضافة مقيدة', 'notes' => 'مخفي', 'done' => 0, 'date' => '2001-01-01']))->assertOk();

        $record = Record::where('name', 'إضافة مقيدة')->firstOrFail();
        $this->assertRecordHas($record, ['notes' => null, 'done' => 0, 'date' => now()->format('Y-m-d')]);
    }

    public function test_partial_update_keeps_the_fields_that_were_not_sent(): void
    {
        $user = $this->makeUser([...self::EDIT_ABILITIES, 'records.financial']);
        $record = $this->fullRecord(['branch_id' => $this->branch()->id]);
        $sent = array_keys($this->requiredPayload());
        $before = $this->snapshot($record, $sent);

        $this->updateRecord($user, $record, $this->requiredPayload())->assertOk();

        $this->assertSame($before, $this->snapshot($record, $sent));
    }

    public function test_social_fields_sent_blank_are_still_cleared(): void
    {
        $user = $this->makeSuperAdmin();
        $record = $this->fullRecord(['branch_id' => $this->branch()->id]);
        $blank = ['displacement_address' => '', 'displacement_status' => '', 'income_status' => '', 'family_burden' => '', 'distributed' => '', 'branch_id' => ''];

        $this->updateRecord($user, $record, $this->requiredPayload($blank))->assertOk();

        $this->assertRecordHas($record, array_fill_keys(array_keys($blank), null));
    }

    public function test_done_changes_only_when_sent(): void
    {
        $user = $this->makeSuperAdmin();
        $record = $this->fullRecord(['consent_path' => 'consents/x.pdf', 'consent_name' => 'x.pdf']);

        $this->updateRecord($user, $record, $this->requiredPayload())->assertOk();
        $this->assertRecordHas($record, ['done' => 1]);

        $this->updateRecord($user, $record, $this->requiredPayload(['done' => 0]))->assertOk();
        $this->assertRecordHas($record, ['done' => 0]);

        $this->updateRecord($user, $record, $this->requiredPayload(['done' => 1]))->assertOk();
        $this->assertRecordHas($record, ['done' => 1]);
    }

    public function test_update_changes_only_the_management_field_that_was_sent(): void
    {
        $user = $this->makeUser([...self::EDIT_ABILITIES, 'records.management']);
        $record = $this->fullRecord(['done' => 0, 'management_status' => 'pending', 'management_notes' => 'ملاحظة الإدارة']);

        $this->updateRecord($user, $record, $this->requiredPayload(['management_status' => 'approved']))->assertOk();
        $this->assertRecordHas($record, ['management_status' => 'approved', 'management_notes' => 'ملاحظة الإدارة']);

        $this->updateRecord($user, $record, $this->requiredPayload(['management_notes' => 'ملاحظة جديدة']))->assertOk();
        $this->assertRecordHas($record, ['management_status' => 'approved', 'management_notes' => 'ملاحظة جديدة']);
    }

    public function test_management_endpoint_changes_only_the_field_that_was_sent(): void
    {
        $user = $this->makeUser(['records.management']);
        $record = $this->fullRecord(['done' => 0, 'management_status' => 'pending', 'management_notes' => 'ملاحظة الإدارة']);

        $this->ajaxAs($user)->post(route('records.management', $record->id), ['management_status' => 'approved'])->assertOk()
            ->assertJson(['status' => 'approved', 'notes' => 'ملاحظة الإدارة']);
        $this->ajaxAs($user)->post(route('records.management', $record->id), ['management_notes' => 'أخرى'])->assertOk()
            ->assertJson(['status' => 'approved', 'notes' => 'أخرى']);
        $this->assertRecordHas($record, ['management_status' => 'approved', 'management_notes' => 'أخرى']);

        // الإرسال الفارغ ما زال يمسح
        $this->ajaxAs($user)->post(route('records.management', $record->id), ['management_status' => '', 'management_notes' => ''])->assertOk();
        $this->assertRecordHas($record, ['management_status' => null, 'management_notes' => null]);
    }

    public function test_branch_update_changes_only_what_was_sent(): void
    {
        $branch = $this->branch();
        $user = $this->makeUser(['records.view', 'records.update'], ['branch_id' => $branch->id]);
        $record = $this->fullRecord(['done' => 0, 'branch_id' => $branch->id, 'eligible' => 1, 'branch_notes' => 'رأي سابق']);
        $before = $this->snapshot($record, ['eligible', 'branch_notes']);

        $this->updateRecord($user, $record, ['branch_notes' => 'رأي جديد'])->assertOk();
        $this->assertRecordHas($record, ['eligible' => 1, 'branch_notes' => 'رأي جديد']);

        $this->updateRecord($user, $record, ['eligible' => '0'])->assertOk();
        $this->assertRecordHas($record, ['eligible' => 0, 'branch_notes' => 'رأي جديد']);

        // «لم يُحدد» المرسلة صراحة تفرّغه
        $this->updateRecord($user, $record, ['eligible' => '', 'name' => 'لا يتغير', 'bed' => ''])->assertOk();
        $this->assertRecordHas($record, ['eligible' => null, 'branch_notes' => 'رأي جديد']);
        $this->assertSame($before, $this->snapshot($record, ['eligible', 'branch_notes']));
    }

    public function test_edit_modal_disables_fields_outside_a_restricted_profile(): void
    {
        $profile = $this->restrictedProfile(['notes']);
        $user = $this->makeUser(self::EDIT_ABILITIES, ['column_profile_id' => $profile->id]);

        foreach ([route('records.index'), route('records.archived')] as $url) {
            $html = $this->actingAs($this->grant($user, 'records.archive'))->get($url)->assertOk()->getContent();

            foreach (['patient_ID', 'date', 'doctor', 'amount', 'done', 'branch_id', 'displacement_status', 'distributed', 'address'] as $field) {
                $this->assertTrue($this->controlIsDisabled($html, $field), "الحقل {$field} يجب أن يكون معطلاً");
            }
            foreach (['name', 'notes'] as $field) {
                $this->assertFalse($this->controlIsDisabled($html, $field), "الحقل {$field} يجب أن يبقى مفعلاً");
            }
        }
    }

    public function test_edit_modal_keeps_fields_enabled_for_unrestricted_users(): void
    {
        $html = $this->actingAs($this->makeSuperAdmin())->get(route('records.index'))->assertOk()->getContent();

        foreach (['name', 'patient_ID', 'date', 'doctor', 'amount', 'done', 'branch_id', 'displacement_status', 'doctor_share', 'bed', 'management_status'] as $field) {
            $this->assertFalse($this->controlIsDisabled($html, $field), "الحقل {$field} يجب أن يبقى مفعلاً");
        }
    }

    private function grant($user, string $ability)
    {
        $user->roles()->firstOrCreate(['role_name' => $ability], ['ability' => 'allow']);

        return $user->fresh();
    }

    private function controlIsDisabled(string $html, string $id): bool
    {
        $form = substr($html, strpos($html, 'id="editForm"'));
        $this->assertSame(1, preg_match('/<(?:input|select|textarea)\b[^>]*\bid="'.$id.'"[^>]*>/s', $form, $match), "الحقل {$id} غير موجود في النموذج");

        return (bool) preg_match('/\sdisabled\b/', $match[0]);
    }
}
