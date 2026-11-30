<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * التغيير الوحيد المسموح على بيانات موجودة: إضافة مفتاحي العمودين الجديدين (جهة الترشيح، الإقرار)
 * إلى ملفات الأعمدة المحفوظة. آمنة عند التكرار، ولا تغير شيئاً آخر في الصف.
 */
return new class extends Migration
{
    private const NEW_COLUMNS = ['nomination_source', 'consent'];

    public function up(): void
    {
        if (! Schema::hasTable('column_profiles') || ! Schema::hasColumn('column_profiles', 'columns')) {
            return;
        }

        foreach (DB::table('column_profiles')->orderBy('id')->get(['id', 'columns']) as $profile) {
            $columns = json_decode((string) $profile->columns, true);
            if (! is_array($columns)) {
                continue;
            }
            $missing = array_values(array_diff(self::NEW_COLUMNS, $columns));
            if ($missing === []) {
                continue;
            }
            DB::table('column_profiles')->where('id', $profile->id)
                ->update(['columns' => json_encode(array_merge(array_values($columns), $missing))]);
        }
    }

    public function down(): void
    {
        // المفاتيح الزائدة غير ضارة (ColumnProfile::validColumns يتجاهل غير المعروف).
    }
};
