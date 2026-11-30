<?php

namespace App\Services;

use Illuminate\Contracts\Database\Query\Builder;

/**
 * شروط البحث النصي في السجلات. جدول السجلات وفلاتر أعمدته تمر من هنا،
 * فتوحيد الكتابة العربية (خطة 2.2، App\Support\ArabicText) يضاف في هذا الملف وحده.
 */
class RecordSearch
{
    /** أعمدة «البحث العام». */
    public const TERM_COLUMNS = ['name', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'anesthesia', 'financier_number', 'address', 'displacement_address', 'notes'];

    /**
     * البحث العام في كل الأعمدة المسموحة.
     *
     * @param  callable(string): bool  $columnAllowed
     */
    public static function applyTerm(Builder $query, string $term, callable $columnAllowed): void
    {
        $query->where(function ($q) use ($term, $columnAllowed) {
            foreach (self::TERM_COLUMNS as $column) {
                if ($columnAllowed($column)) {
                    self::like($q, $column, 'records.'.$column, $term, 'or');
                }
            }
        });
    }

    /**
     * «يحتوي على» في عمود واحد (فلتر العمود وبحث قائمة قيمه).
     *
     * @param  string  $column  مفتاح العمود في الواجهة (مثل name أو financier)
     * @param  string  $expression  اسمه المؤهل في الاستعلام (مثل records.name أو financiers.name)
     */
    public static function like(Builder $query, string $column, string $expression, string $term, string $boolean = 'and'): void
    {
        $query->where($expression, 'like', '%'.self::escapeLike($term).'%', $boolean);
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }
}
