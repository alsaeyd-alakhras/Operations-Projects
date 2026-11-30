<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * الممول هو نفسه «المؤسسة» في جهة الترشيح. الربط بالسجلات عبر financier_number (نص) بدون مفتاح خارجي.
 */
class Financier extends Model
{
    use HasFactory;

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
}
