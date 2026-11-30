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
