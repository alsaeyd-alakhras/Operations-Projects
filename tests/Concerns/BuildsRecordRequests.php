<?php

namespace Tests\Concerns;

use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\Record;
use App\Models\User;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

trait BuildsRecordRequests
{
    protected const FINANCIAL = ['doctor_share', 'anesthesiologists_share', 'bed', 'private'];

    protected const EDIT_ABILITIES = ['records.view', 'records.create', 'records.update', 'records.date'];

    /** سجل بكل الحقول معبأة بقيم معروفة، ليظهر أي مسح. */
    protected function fullRecord(array $attributes = []): Record
    {
        return $this->makeRecord($attributes + [
            'done' => 1,
            'date' => '2025-03-10',
            'name' => 'مريض قديم',
            'financier_number' => '77',
            'age' => '40',
            'patient_ID' => '123456789',
            'phone_number1' => '0591111111',
            'phone_number2' => '0592222222',
            'operation' => 'عملية قديمة',
            'doctor' => 'طبيب قديم',
            'amount' => 1000,
            'doctor_share' => 400,
            'anesthesia' => 'تخدير قديم',
            'anesthesiologists_share' => 120,
            'bed' => 80,
            'private' => 50,
            'notes' => 'ملاحظة قديمة',
            'notes_2' => 'ملاحظة ثانوية',
            'address' => 'العنوان الحالي القديم',
            'displacement_address' => 'العنوان السابق القديم',
            'displacement_status' => 'displaced_tent',
            'income_status' => 'unemployed',
            'family_burden' => 'high',
            'distributed' => 1,
            // «مريض قديم»: بلا جهة ترشيح
            'nomination_source' => null,
        ]);
    }

    /** الحد الأدنى من الحقول الإجبارية، بقيم جديدة. */
    protected function requiredPayload(array $extra = []): array
    {
        return $extra + [
            'name' => 'اسم معدل',
            'date' => '2025-04-01',
            'patient_ID' => '987654321',
            'age' => '41',
            'phone_number1' => '0593333333',
            'operation' => 'عملية جديدة',
            'doctor' => 'طبيب جديد',
            'amount' => '2000',
        ];
    }

    /** كل الحقول الإجبارية للسجل الجديد (App\Support\RecordRules::forNew) بقيم صحيحة. */
    protected function strictPayload(array $extra = []): array
    {
        return $this->requiredPayload($extra + [
            'branch_id' => $extra['branch_id'] ?? $this->branch()->id,
            'address' => 'العنوان الحالي',
            'displacement_address' => 'العنوان السابق',
            'displacement_status' => 'resident_safe',
            'income_status' => 'unemployed',
            'family_burden' => 'none',
            'nomination_source' => 'yafa_secretariat',
        ]);
    }

    /** ما ترسله نافذة التعديل: قيم السجل الحالية للحقول الأساسية، مع ما تغيره. */
    protected function formPayload(Record $record, array $changes = []): array
    {
        $current = $this->freshRecord($record)->getAttributes();
        $fields = ['name', 'date', 'patient_ID', 'age', 'phone_number1', 'operation', 'doctor', 'amount', 'branch_id', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden'];

        return $changes + array_intersect_key($current, array_flip($fields));
    }

    /** ما ترسله نافذة التعديل فعلاً: كل حقولها بقيم رد edit نصوصاً (الفارغ سلسلة فارغة)، مع ما تغيره. */
    protected function modalPayload(User $user, Record $record, array $changes = []): array
    {
        $json = $this->ajaxAs($user)->get(route('records.edit', $record->id))->assertOk()->json();
        $fields = ['done', 'date', 'name', 'financier_number', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'notes', 'notes_2', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id', 'eligible', 'branch_notes', 'management_status', 'management_notes', 'nomination_source'];
        $payload = [];
        foreach ($fields as $field) {
            if (array_key_exists($field, $json)) {
                $payload[$field] = is_bool($json[$field]) ? (string) (int) $json[$field] : (string) $json[$field];
            }
        }

        return $changes + $payload;
    }

    protected function branch(): Branch
    {
        return Branch::create(['name' => 'فرع '.Str::random(8)]);
    }

    protected function restrictedProfile(array $columns): ColumnProfile
    {
        return ColumnProfile::create(['name' => 'مقيد '.Str::random(8), 'columns' => $columns, 'restricted' => true]);
    }

    protected function ajaxAs(User $user): static
    {
        return $this->actingAs($user)->withHeaders(['X-Requested-With' => 'XMLHttpRequest', 'Accept' => 'application/json']);
    }

    protected function updateRecord(User $user, Record $record, array $data): TestResponse
    {
        return $this->ajaxAs($user)->put(route('records.update', $record->id), $data);
    }

    /** إعدادات RecordsPage.config المرسلة لسكربتات صفحة الجدول. */
    protected function pageConfig(User $user, string $url): array
    {
        $html = $this->actingAs($user)->get($url)->assertOk()->getContent();
        $this->assertSame(1, preg_match('/RecordsPage\.config = (\{.*?\});<\/script>/s', $html, $match), 'إعدادات الصفحة غير موجودة');

        return json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
    }

    protected function assertRecordHas(Record $record, array $expected): void
    {
        $fresh = $this->freshRecord($record)->getAttributes();
        foreach ($expected as $key => $value) {
            $this->assertEquals($value, $fresh[$key], "قيمة الحقل {$key} غير متوقعة");
            if ($value === null) {
                $this->assertNull($fresh[$key], "الحقل {$key} يجب أن يكون فارغاً");
            } else {
                $this->assertNotNull($fresh[$key], "الحقل {$key} مُسح");
            }
        }
    }

    /** كل قيم السجل عدا الحقول المستثناة (للمقارنة قبل/بعد). */
    protected function snapshot(Record $record, array $except = []): array
    {
        return array_diff_key($this->freshRecord($record)->getAttributes(), array_flip([...$except, 'updated_at']));
    }
}
