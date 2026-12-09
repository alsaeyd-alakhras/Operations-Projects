<?php

namespace App\Support;

use App\Models\Record;
use Illuminate\Validation\Rule;

/**
 * قواعد التحقق الوحيدة لبيانات السجل، يستخدمها نموذج الإضافة/التعديل والاستيراد (خطة 1.4).
 * - forNew(): السجلات الجديدة (الإجبارية كاملة).
 * - forLegacy(): السجل القديم عند تعديله (قواعد اليوم دون إجبار على النواقص).
 * رد المكتب وقرار الإدارة و«تمت» ليست من حقول الإدخال (App\Services\RecordWorkflow).
 */
class RecordRules
{
    /** الحقول الإجبارية للسجل الجديد. */
    public const REQUIRED = ['date', 'name', 'patient_ID', 'age', 'phone_number1', 'operation', 'doctor', 'amount', 'branch_id', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'nomination_source'];

    public const PATIENT_ID_PATTERN = '/^[0-9]{9}$/';

    public const PHONE_PATTERN = '/^05[0-9]{8}$/';

    /** $record = null أو سجل له جهة ترشيح => القواعد الكاملة؛ السجل القديم => قواعد اليوم. */
    public static function for(?Record $record = null): array
    {
        return $record && $record->exists && $record->isLegacy() ? self::forLegacy() : self::forNew();
    }

    public static function forNew(): array
    {
        $text = ['required', 'string', 'max:255'];
        // الحدود العليا تطابق أنواع الأعمدة في القاعدة (int و bigint)
        $money = ['nullable', 'numeric', 'min:0', 'max:2147483647'];

        return [
            'date' => ['required', 'date'],
            'name' => $text,
            'patient_ID' => ['required', 'regex:'.self::PATIENT_ID_PATTERN],
            'age' => ['required', 'numeric', 'min:0', 'max:150'],
            'phone_number1' => ['required', 'regex:'.self::PHONE_PATTERN],
            'phone_number2' => ['nullable', 'regex:'.self::PHONE_PATTERN],
            'operation' => $text,
            'doctor' => $text,
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999999'],
            'branch_id' => ['required', 'integer', 'exists:branches,id'],
            'address' => $text,
            'displacement_address' => $text,
            'displacement_status' => ['required', Rule::in(array_keys(Record::DISPLACEMENT_STATUSES))],
            'income_status' => ['required', Rule::in(array_keys(Record::INCOME_STATUSES))],
            'family_burden' => ['required', Rule::in(array_keys(Record::FAMILY_BURDENS))],
            'nomination_source' => ['required', Rule::in(array_keys(Record::NOMINATION_SOURCES))],
            'financier_number' => ['nullable', 'required_if:nomination_source,'.Record::SOURCE_INSTITUTION, 'integer', 'min:0', 'max:999999999999'],
            'anesthesia' => ['nullable', 'string', 'max:255'],
            'doctor_share' => $money,
            'anesthesiologists_share' => $money,
            'bed' => $money,
            ...(Record::showsPrivate() ? ['private' => $money] : []),
            'distributed' => ['nullable', 'boolean'],
            'notes' => ['nullable', 'string'],
            'notes_2' => ['nullable', 'string'],
        ];
    }

    public static function forLegacy(): array
    {
        return [
            'name' => 'required|string',
            'date' => 'required|date',
            'patient_ID' => 'required|integer',
            'age' => 'numeric|min:0|max:150',
            'phone_number1' => 'required',
            'operation' => 'required',
            'doctor' => 'required',
            'amount' => 'required',
            'displacement_status' => ['nullable', Rule::in(array_keys(Record::DISPLACEMENT_STATUSES))],
            'income_status' => ['nullable', Rule::in(array_keys(Record::INCOME_STATUSES))],
            'family_burden' => ['nullable', Rule::in(array_keys(Record::FAMILY_BURDENS))],
            'displacement_address' => ['nullable', 'string', 'max:255'],
            'distributed' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
            'nomination_source' => ['nullable', Rule::in(array_keys(Record::NOMINATION_SOURCES))],
        ];
    }

    /** قواعد الحقول المعطاة فقط (ما يحق للمستخدم كتابته). */
    public static function only(array $rules, array $fields): array
    {
        return array_intersect_key($rules, array_flip($fields));
    }

    /** أسماء الحقول بالعربية لرسائل الخطأ وأعمدة الاستيراد. */
    public static function attributes(): array
    {
        return [
            'date' => 'التاريخ',
            'name' => 'اسم المريض',
            'patient_ID' => 'رقم الهوية',
            'age' => 'العمر',
            'phone_number1' => 'جوال 1',
            'phone_number2' => 'جوال 2',
            'operation' => 'العملية',
            'doctor' => 'الطبيب',
            'amount' => 'التكلفة',
            'branch_id' => 'الفرع',
            'address' => 'العنوان الحالي',
            'displacement_address' => 'العنوان السابق',
            'displacement_status' => 'حالة النزوح',
            'income_status' => 'الدخل',
            'family_burden' => 'حجم الأسرة',
            'nomination_source' => 'جهة الترشيح',
            'financier_number' => 'رقم الممول',
            'anesthesia' => 'طبيب التخدير',
            'doctor_share' => 'حصة الطبيب',
            'anesthesiologists_share' => 'حصة التخدير',
            'bed' => 'المبيت',
            'private' => 'خاص',
            'distributed' => 'تم التوزيع',
            'notes' => 'ملاحظات',
            'notes_2' => 'ملاحظات ثانوية',
        ];
    }

    public static function messages(): array
    {
        return [
            'required' => 'حقل «:attribute» مطلوب',
            'required_if' => 'حقل «:attribute» مطلوب عندما تكون جهة الترشيح مؤسسة',
            'patient_ID.regex' => 'رقم الهوية 9 أرقام',
            'phone_number1.regex' => 'رقم الجوال 10 أرقام تبدأ بـ05',
            'phone_number2.regex' => 'رقم الجوال 10 أرقام تبدأ بـ05',
            'numeric' => 'حقل «:attribute» يجب أن يكون رقماً',
            'integer' => 'حقل «:attribute» يجب أن يكون رقماً صحيحاً',
            'date' => 'حقل «:attribute» ليس تاريخاً صحيحاً',
            'in' => 'قيمة «:attribute» غير معروفة',
            'exists' => 'قيمة «:attribute» غير موجودة',
            'string' => 'حقل «:attribute» يجب أن يكون نصاً',
            'boolean' => 'قيمة «:attribute» غير معروفة',
            'min' => 'قيمة «:attribute» أقل من المسموح',
            'max' => 'قيمة «:attribute» أكبر أو أطول من المسموح',
        ];
    }
}
