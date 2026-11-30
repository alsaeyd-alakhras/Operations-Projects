<?php

namespace App\Services;

use App\Support\ArabicText;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * شروط البحث النصي في السجلات (خطة 2.2). جدول السجلات وفلاتر أعمدته والبحث في الصفحات الأخرى
 * تمر كلها من هنا، فتوحيد الكتابة العربية (أ/ا، ة/ه، ى/ي) والأرقام العربية واحد في الجميع.
 * النص المخزن لا يتغير: التوحيد على نص البحث وعلى تعبير المقارنة فقط.
 */
class RecordSearch
{
    /** أعمدة «البحث العام». */
    public const TERM_COLUMNS = ['name', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'anesthesia', 'financier_number', 'address', 'displacement_address', 'notes'];

    /** أعمدة التعريف بالحالة: بها وحدها يُبحث في الصفحات الأخرى. */
    public const IDENTITY_COLUMNS = ['name', 'patient_ID', 'phone_number1', 'phone_number2'];

    /** أقل طول لنص يستدعي البحث في الصفحات الأخرى. */
    public const MIN_TERM_LENGTH = 2;

    private const MAX_VALUES = 500;

    private const NUMBER_COLUMNS = ['patient_ID', 'phone_number1', 'phone_number2', 'financier_number'];

    /** أرقام قد تكون مخزنة بلا صفرها الأول (استيراد إكسيل يسقطه). */
    private const LEADING_ZERO_COLUMNS = ['patient_ID', 'phone_number1', 'phone_number2'];

    private const ARABIC_DIGITS = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

    private const PERSIAN_DIGITS = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

    /**
     * البحث العام في كل الأعمدة المسموحة.
     *
     * @param  callable(string): bool  $columnAllowed
     */
    public static function applyTerm(Builder $query, string $term, callable $columnAllowed): void
    {
        self::anyColumn($query, self::TERM_COLUMNS, $term, $columnAllowed);
    }

    /**
     * «يحتوي على» في عمود واحد (فلتر العمود وبحث قائمة قيمه).
     *
     * @param  string  $column  مفتاح العمود في الواجهة (مثل name أو financier)
     * @param  string  $expression  اسمه المؤهل في الاستعلام (مثل records.name أو financiers.name)، مكتوب في الكود
     */
    public static function like(Builder $query, string $column, string $expression, string $term, string $boolean = 'and'): void
    {
        $needle = self::needle($column, $term);
        $conditions = [];
        $bindings = [];
        if ($needle !== '') {
            $sql = self::comparable($expression, $needle);
            $conditions[] = $sql.' LIKE ?';
            $bindings[] = '%'.self::escapeLike($needle).'%';
            if (in_array($column, self::LEADING_ZERO_COLUMNS, true) && preg_match('/^0\d{2,}$/', $needle)) {
                $conditions[] = $sql.' LIKE ?';
                $bindings[] = self::escapeLike(substr($needle, 1)).'%';
            }
        }
        // النص كما كُتب يبقى مطابقاً أيضاً (تشكيل أو تطويل محفوظ في السجل نفسه)
        if ($needle !== $term || $conditions === []) {
            $conditions[] = self::wrap($expression).' LIKE ?';
            $bindings[] = '%'.self::escapeLike($term).'%';
        }

        $query->whereRaw('('.implode(' OR ', $conditions).')', $bindings, $boolean);
    }

    /** توحيد نص البحث: حروف عربية، فراغات، وأرقام عربية إلى إنجليزية. */
    public static function normalize(?string $term): string
    {
        $term = str_replace(self::ARABIC_DIGITS, range(0, 9), (string) $term);
        $term = str_replace(self::PERSIAN_DIGITS, range(0, 9), $term);

        return ArabicText::normalize($term);
    }

    public static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    // ===== البحث في الصفحات الأخرى =====

    /**
     * ما يُبحث عنه خارج الصفحة الحالية: البحث العام وفلاتر أعمدة التعريف، من الأعمدة المسموحة فقط.
     * null = لا شيء يستحق البحث (فلا تُرجع كل السجلات أبداً).
     *
     * @param  mixed  $filters  مصفوفة فلاتر الجدول أو نصها JSON
     * @param  callable(string): bool  $columnAllowed
     * @return array{term: ?string, columns: array<string, array{values: list<string>, contains: string}>}|null
     */
    public static function identityCriteria(mixed $term, mixed $filters, callable $columnAllowed): ?array
    {
        $term = is_string($term) ? trim($term) : '';
        $term = mb_strlen(self::normalize($term)) >= self::MIN_TERM_LENGTH ? $term : null;
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
        }

        $columns = [];
        $specific = $term !== null;
        foreach (self::IDENTITY_COLUMNS as $column) {
            $filter = is_array($filters) ? ($filters[$column] ?? null) : null;
            if ($filter === null || ! $columnAllowed($column)) {
                continue;
            }
            $filter = is_array($filter) ? $filter : ['values' => [$filter]];
            $values = $filter['values'] ?? (array_is_list($filter) ? $filter : []);
            $values = array_values(array_filter(array_map(
                fn ($value) => is_scalar($value) ? trim((string) $value) : '',
                (array) $values,
            ), fn (string $value) => $value !== ''));
            $values = array_slice($values, 0, self::MAX_VALUES);
            $contains = is_string($filter['contains'] ?? null) ? trim($filter['contains']) : '';
            if ($values === [] && $contains === '') {
                continue;
            }
            $columns[$column] = ['values' => $values, 'contains' => $contains];
            $specific = $specific || $values !== [] || mb_strlen(self::normalize($contains)) >= self::MIN_TERM_LENGTH;
        }

        return $specific ? ['term' => $term, 'columns' => $columns] : null;
    }

    /**
     * يطبق ناتج identityCriteria كما يطبقه الجدول: OR داخل العمود الواحد، وAND بين الأعمدة والبحث العام.
     *
     * @param  array{term: ?string, columns: array<string, array{values: list<string>, contains: string}>}  $criteria
     * @param  callable(string): bool  $columnAllowed
     */
    public static function applyIdentity(Builder $query, array $criteria, callable $columnAllowed): void
    {
        if ($criteria['term'] !== null) {
            self::anyColumn($query, self::IDENTITY_COLUMNS, $criteria['term'], $columnAllowed);
        }
        foreach ($criteria['columns'] as $column => $filter) {
            $query->where(function ($q) use ($column, $filter) {
                if ($filter['values'] !== []) {
                    self::equalsAny($q, $column, 'records.'.$column, $filter['values']);
                }
                if ($filter['contains'] !== '') {
                    self::like($q, $column, 'records.'.$column, $filter['contains'], 'or');
                }
            });
        }
    }

    /** النص موجود في أي عمود مسموح من القائمة. بلا عمود مسموح لا يطابق شيئاً. */
    private static function anyColumn(Builder $query, array $columns, string $term, callable $columnAllowed): void
    {
        $columns = array_filter($columns, $columnAllowed);
        $query->where(function ($q) use ($columns, $term) {
            foreach ($columns as $column) {
                self::like($q, $column, 'records.'.$column, $term, 'or');
            }
            if ($columns === []) {
                $q->whereRaw('1 = 0');
            }
        });
    }

    /** قيمة مختارة من قائمة العمود، أينما كُتبت بصيغة أخرى لنفس النص أو الرقم. */
    private static function equalsAny(Builder $query, string $column, string $expression, array $values): void
    {
        $needles = [];
        foreach ($values as $value) {
            $needle = self::needle($column, $value);
            if ($needle === '') {
                $needle = $value;
            }
            $needles[] = $needle;
            if (in_array($column, self::LEADING_ZERO_COLUMNS, true) && preg_match('/^\d{3,}$/', $needle)) {
                $needles[] = $needle[0] === '0' ? substr($needle, 1) : '0'.$needle;
            }
        }
        $needles = array_values(array_unique($needles));
        $sql = self::comparable($expression, implode(' ', $needles));

        $query->whereRaw($sql.' IN ('.implode(',', array_fill(0, count($needles), '?')).')', $needles, 'or');
    }

    /** نص البحث الموحد لعمود؛ في أعمدة الأرقام تُحذف الفواصل («059-123 4567»). */
    private static function needle(string $column, string $term): string
    {
        $needle = self::normalize($term);
        if (in_array($column, self::NUMBER_COLUMNS, true) && preg_match('/^[\d\s()+.\/-]*\d[\d\s()+.\/-]*$/', $needle)) {
            $needle = preg_replace('/\D+/', '', $needle);
        }

        return $needle;
    }

    /**
     * تعبير العمود موحداً بقدر ما يحتاجه نص البحث (الاستبدال الذي لا يغير النتيجة لا يُضاف).
     */
    private static function comparable(string $expression, string $needle): string
    {
        $sql = self::wrap($expression);
        // فراغات متكررة في المخزن
        if (str_contains($needle, ' ')) {
            $sql = "REPLACE(REPLACE({$sql}, '  ', ' '), '  ', ' ')";
        }
        if (preg_match('/[اهي]/u', $needle)) {
            $sql = ArabicText::sqlNormalize($sql);
        }
        if (preg_match('/[0-9]/', $needle)) {
            foreach (self::ARABIC_DIGITS as $digit => $arabic) {
                $sql = "REPLACE({$sql}, '{$arabic}', '{$digit}')";
            }
        }

        return $sql;
    }

    private static function wrap(string $expression): string
    {
        return DB::connection()->getQueryGrammar()->wrap($expression);
    }
}
