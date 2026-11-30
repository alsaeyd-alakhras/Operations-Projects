<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * الممول هو نفسه «المؤسسة» في جهة الترشيح. الربط بالسجلات عبر financier_number (نص) بدون مفتاح خارجي.
 */
class Financier extends Model
{
    use HasFactory;

    /** أعلام المشروع (العمود => التسمية) بترتيب عرضها. */
    public const FLAGS = [
        'completion_project' => 'إنتهاء المشروع',
        'push_project' => 'دفع المشروع',
        'project_distribution' => 'توزيع المشروع',
        'project_archive' => 'أرشفة المشروع',
    ];

    /** العمود archive إلزامي بلا قيمة افتراضية في القاعدة الحقيقية (أُضيف يدوياً). */
    protected $attributes = ['archive' => 0];

    protected $fillable = [
        'financier_number',
        'name',
        'stage',
        'maneger_name',
        'amount_ils',
        'number_cases',
        'completion_project',
        'push_project',
        'project_distribution',
        'project_archive',
        'archive',
    ];

    /** رقم الممول المقترح: أكبر رقم في الممولين وفي السجلات معاً + 1 (خطة 1.5). */
    public static function suggestedNumber(): int
    {
        $max = fn (string $table) => (int) DB::table($table)
            ->whereRaw("financier_number REGEXP '^[0-9]+$'")
            ->max(DB::raw('CAST(financier_number AS UNSIGNED)'));

        return max($max('financiers'), $max('records')) + 1;
    }

    /** عدد السجلات المرتبطة برقم ممول، في كل الفروع والصفحات. */
    public static function recordsCountFor(int|string|null $number): int
    {
        return blank($number) ? 0 : DB::table('records')->where('financier_number', (string) $number)->count();
    }

    public static function numberExists(int|string|null $number): bool
    {
        return ! blank($number) && self::where('financier_number', (string) $number)->exists();
    }

    /** رقم الممول المرتبط بسجلات لا يمكن تغييره. */
    public function isNumberLocked(): bool
    {
        return self::recordsCountFor($this->financier_number) > 0;
    }

    /** ممول أُضيف برقم واسم فقط (من نموذج الحالة أو من أرقام السجلات) ولم تُستكمل بياناته. */
    public function isIncomplete(): bool
    {
        return blank($this->stage) || is_null($this->amount_ils) || is_null($this->number_cases);
    }

    /**
     * عدد الحالات المسجلة والمنفذة لكل رقم ممول (قراءة فقط؛ قيد الفرع يسري على المستخدم الحالي).
     * الأعمدة: financier_number, registered, done_count.
     */
    public static function caseCounts(): Builder
    {
        return Record::query()
            ->selectRaw('records.financier_number, COUNT(*) as registered, SUM(CASE WHEN records.done = 1 THEN 1 ELSE 0 END) as done_count')
            ->whereNotNull('records.financier_number')
            ->groupBy('records.financier_number');
    }

    /** سجلات لها رقم ممول غير موجود في جدول الممولين (قيد الفرع يسري على المستخدم الحالي). */
    public static function recordsWithoutFinancier(): Builder
    {
        return Record::query()
            ->whereNotNull('records.financier_number')
            ->whereRaw("TRIM(records.financier_number) <> ''")
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('financiers')
                ->whereColumn('financiers.financier_number', 'records.financier_number'));
    }
}
