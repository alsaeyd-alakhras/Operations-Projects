<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ملف أعمدة: مجموعة جاهزة من أعمدة جدول السجلات (شبيه بالدور).
 * - غير مقيّد: الأعمدة هي العرض الافتراضي فقط والمستخدم يغيّرها بحرية.
 * - مقيّد: السيرفر لا يرسل ولا يصدّر ولا يسمح بالتصفية إلا بهذه الأعمدة.
 */
class ColumnProfile extends Model
{
    /** المصدر الوحيد لأعمدة الجدول القابلة للتحكم (اسم العمود => التسمية). اسم المريض دائمًا ظاهر. */
    public const COLUMNS = [
        'done' => 'تمت',
        'date' => 'التاريخ',
        'financier' => 'اسم الممول',
        'financier_number' => 'رقم الممول',
        'allocation' => 'رقم التخصيص',
        'age' => 'العمر',
        'patient_ID' => 'رقم الهوية',
        'phone_number1' => 'جوال 1',
        'phone_number2' => 'جوال 2',
        'operation' => 'العملية',
        'doctor' => 'الطبيب',
        'eligible_label' => 'يستحق',
        'branch_name' => 'الفرع',
        'branch_notes' => 'ملاحظات الفرع',
        'management_status' => 'موافقة الإدارة',
        'nomination_source' => 'جهة الترشيح',
        'consent' => 'الملفات',
        'amount' => 'التكلفة',
        'doctor_share' => 'حصة الطبيب',
        'anesthesia' => 'طبيب التخدير',
        'anesthesiologists_share' => 'حصة التخدير',
        'bed' => 'المبيت',
        'private' => 'خاص',
        'address' => 'العنوان الحالي',
        'displacement_address' => 'العنوان السابق',
        'displacement_status' => 'حالة النزوح والسكن وتضرر البيت',
        'income_status' => 'مصادر الدخل والوضع المالي',
        'family_burden' => 'حجم الأسرة والحالات الخاصة',
        'distributed' => 'تم التوزيع',
        'notes' => 'ملاحظات',
        'notes_2' => 'ملاحظات ثانوية',
        'user_name' => 'المستخدم',
        'closure_reason' => 'سبب الإغلاق',
        'closure_notes' => 'ملاحظة الإغلاق',
        'closed_by' => 'أغلقها',
        'closed_at' => 'تاريخ الإغلاق',
        'funded' => 'قبض المال',
        'paid' => 'الصرف',
        'paid_amount' => 'المبلغ المصروف',
    ];

    /** أعمدة تخص صفحات بعينها (الإغلاق، القبض والصرف): لا يخفيها ملف غير مقيّد من العرض الافتراضي. */
    public const SHOWN_BY_DEFAULT = ['closure_reason', 'closure_notes', 'closed_by', 'closed_at', 'funded', 'paid', 'paid_amount'];

    /** مجموعات العرض في نموذج الإنشاء. */
    public const GROUPS = [
        'أساسية' => ['done', 'date', 'financier', 'financier_number', 'allocation', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'eligible_label', 'branch_name', 'branch_notes', 'management_status', 'nomination_source', 'consent'],
        'مالية' => ['amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private'],
        'توزيع واجتماعية' => ['address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed'],
        'ملاحظات' => ['notes', 'notes_2', 'user_name'],
        'الإغلاق والصرف' => ['closure_reason', 'closure_notes', 'closed_by', 'closed_at', 'funded', 'paid', 'paid_amount'],
    ];

    /** أعمدة لا يراها مستخدم الفرع أبداً مهما كان ملفه: المالية وملف الإقرار والقبض والصرف. */
    public const BRANCH_FORBIDDEN = ['amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'consent', 'funded', 'paid', 'paid_amount'];

    /** مفاتيح بيانات DataTables/التصدير التي يجب تفريغها عند منع العمود. */
    public const DATA_KEYS = [
        'financier' => ['financier', 'financier_name'],
        'allocation' => ['allocation', 'allocation_number', 'allocation_year'],
        'eligible_label' => ['eligible', 'eligible_label'],
        'branch_name' => ['branch_id', 'branch_name', 'branch_name_sql'],
        'management_status' => ['management_status', 'management_status_label', 'management_notes'],
        'displacement_status' => ['displacement_status', 'displacement_status_label'],
        'income_status' => ['income_status', 'income_status_label'],
        'family_burden' => ['family_burden', 'family_burden_label'],
        'distributed' => ['distributed', 'distributed_label'],
        'nomination_source' => ['nomination_source', 'nomination_source_label'],
        'closure_reason' => ['closure_reason', 'closure_reason_label'],
        'closed_by' => ['closed_by', 'closed_by_name'],
        'closed_at' => ['closed_at', 'closed_at_label'],
        'funded' => ['funded_label'],
        'paid' => ['paid_label', 'paid_on_sql', 'disbursement_id'],
        'consent' => ['consent', 'consent_url', 'consent_upload_url', 'consent_name', 'consent_path', 'consent_uploaded_at', 'consent_uploaded_by', 'has_exit_file', 'files_count', 'files_url', 'identity_path', 'identity_name', 'identity_uploaded_at', 'identity_uploaded_by', 'other_path', 'other_name', 'other_uploaded_at', 'other_uploaded_by'],
    ];

    /** مفتاح فلتر الواجهة => اسم العمود (حيث يختلفان). */
    public const FILTER_ALIASES = [
        'eligible' => 'eligible_label',
        'management_notes' => 'management_status',
    ];

    protected $fillable = ['name', 'columns', 'restricted'];

    protected function casts(): array
    {
        return ['columns' => 'array', 'restricted' => 'boolean'];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    /** الأعمدة المحفوظة بعد تنقيتها من أي اسم غير معروف. */
    public function validColumns(): array
    {
        return array_values(array_intersect(array_keys(self::COLUMNS), (array) $this->columns));
    }

    /** اسم العمود المقابل لمفتاح فلتر. */
    public static function columnForFilter(string $key): string
    {
        return self::FILTER_ALIASES[$key] ?? $key;
    }

    /** مفاتيح البيانات التي تخص عمودًا واحدًا. */
    public static function dataKeys(string $column): array
    {
        return self::DATA_KEYS[$column] ?? [$column];
    }

    /** تفريغ قيم الأعمدة غير المسموحة من صف (مصفوفة) مع إبقاء المفاتيح حتى لا تفشل القوالب. */
    public static function stripRow(array $row, ?array $allowed): array
    {
        if ($allowed === null) {
            return $row;
        }
        foreach (array_diff(array_keys(self::COLUMNS), $allowed) as $column) {
            foreach (self::dataKeys($column) as $key) {
                if (array_key_exists($key, $row)) {
                    $row[$key] = null;
                }
            }
        }

        return $row;
    }

    /** ملفات افتراضية؛ لا تعدّل ما أنشأه المستخدم (firstOrCreate بالاسم). */
    public static function seedDefaults(): void
    {
        $all = array_keys(self::COLUMNS);
        $basic = self::GROUPS['أساسية'];
        $defaults = [
            ['إدارة', $all, false],
            ['مالية', array_merge($basic, self::GROUPS['مالية']), false],
            ['عمليات', $basic, false],
            ['فرع', $basic, true],
            ['كامل', $all, false],
        ];
        foreach ($defaults as [$name, $columns, $restricted]) {
            self::firstOrCreate(['name' => $name], ['columns' => $columns, 'restricted' => $restricted]);
        }
    }
}
