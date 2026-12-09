<?php

namespace App\Services\RecordImport;

use App\Models\Record;
use App\Support\ArabicText;
use App\Support\RecordRules;

/**
 * أعمدة ملف الاستيراد، يشترك فيها النموذج المولد وقراءة الملف.
 * جهة الترشيح والمؤسسة تُحددان عند التأكيد، و«تمت» وقرارا المكتب والإدارة لا تُستورد.
 */
final class ImportColumns
{
    /** الحقول المستوردة بترتيبها في النموذج. */
    public const FIELDS = ['date', 'name', 'patient_ID', 'age', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'branch_id', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'anesthesia', 'doctor_share', 'anesthesiologists_share', 'bed', 'private', 'distributed', 'notes', 'notes_2'];

    /** الحقول المستوردة فعلاً: بدون «خاص» ما دام مخفياً. */
    public static function fields(): array
    {
        return array_values(array_filter(self::FIELDS, fn (string $field) => $field !== 'private' || Record::showsPrivate()));
    }

    /** أسماء أخرى مقبولة لعنوان العمود (منها عناوين النموذج القديم). */
    private const ALIASES = [
        'date' => ['تاريخ', 'تاريخ السجل'],
        'name' => ['الاسم', 'اسم'],
        'patient_ID' => ['الهوية', 'هوية', 'رقم هوية'],
        'age' => ['عمر'],
        'phone_number1' => ['جوال', 'الجوال', 'رقم الجوال'],
        'phone_number2' => ['جوال آخر'],
        'operation' => ['عملية'],
        'doctor' => ['اسم الطبيب', 'طبيب'],
        'amount' => ['تكلفة', 'المبلغ'],
        'branch_id' => ['المكتب'],
        'displacement_address' => ['العنوان قبل النزوح'],
        'displacement_status' => ['حالة النزوح والسكن وتضرر البيت'],
        'income_status' => ['مصادر الدخل', 'مصادر الدخل والوضع المالي'],
        'family_burden' => ['حجم الأسرة والحالات الخاصة'],
    ];

    /** أعمدة معروفة لا تُقرأ من الملف لأن المؤسسة تُختار عند التأكيد. */
    private const ORGANISATION_HEADERS = ['رقم الممول', 'اسم الممول', 'ممول', 'الممول', 'المؤسسة', 'جهة الترشيح'];

    public static function label(string $field): string
    {
        return RecordRules::attributes()[$field];
    }

    /** @param  list<string>  $fields */
    public static function labels(array $fields): string
    {
        return implode('، ', array_map(self::label(...), array_values($fields)));
    }

    public static function isRequired(string $field): bool
    {
        return in_array($field, RecordRules::REQUIRED, true);
    }

    /** خيارات الحقول ذات القائمة الثابتة (المفتاح المخزن => التسمية). */
    public static function choices(string $field): array
    {
        return match ($field) {
            'displacement_status' => Record::DISPLACEMENT_STATUSES,
            'income_status' => Record::INCOME_STATUSES,
            'family_burden' => Record::FAMILY_BURDENS,
            default => [],
        };
    }

    /** الحقل المقابل لعنوان عمود، أو null لعنوان غير معروف. يتجاهل «*» و«(إجباري)» والفراغات وفروق الكتابة. */
    public static function fieldFor(string $header): ?string
    {
        static $map = null;
        if ($map === null) {
            $map = [];
            foreach (self::fields() as $field) {
                foreach (array_merge([self::label($field)], self::ALIASES[$field] ?? []) as $name) {
                    $map[self::headerKey($name)] = $field;
                }
            }
        }

        return $map[self::headerKey($header)] ?? null;
    }

    public static function isOrganisationHeader(string $header): bool
    {
        return in_array(self::headerKey($header), array_map(self::headerKey(...), self::ORGANISATION_HEADERS), true);
    }

    private static function headerKey(string $header): string
    {
        $header = preg_replace('/\([^)]*\)/u', '', $header);

        return mb_strtolower(preg_replace('/[\s_*:]+/u', '', ArabicText::normalize($header)));
    }
}
