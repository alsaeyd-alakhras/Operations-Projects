<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** الحالات المنفذة («تمت») تخرج من الأرشيف إلى «تم التنفيذ»؛ الأرشيف يبقى لغير المنفذة فقط. */
    public function up(): void
    {
        // Query Builder لا Eloquent: لا مستخدم مسجل وقت الهجرة، ولا يتغير updated_at ولا done_at
        DB::table('records')->where('archived', 1)->where('done', 1)->update(['archived' => 0]);
    }

    /** لا رجوع: بعد الهجرة لا يمكن تمييز ما كان مؤرشفاً. الاسترجاع من النسخة الاحتياطية. */
    public function down(): void
    {
    }
};
