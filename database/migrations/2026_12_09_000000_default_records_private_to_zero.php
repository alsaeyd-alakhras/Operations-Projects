<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

/**
 * حقل «خاص» مخفي من الواجهة، فتصير قيمته الافتراضية للسجلات الجديدة 0.
 * القيم القديمة (ومنها الفارغة) لا تُمس، وإظهار الحقل من جديد لا يحتاج هجرة.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('records', 'private')) {
            Schema::table('records', fn ($table) => $table->integer('private')->nullable()->default(0)->comment('خاص')->change());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('records', 'private')) {
            Schema::table('records', fn ($table) => $table->integer('private')->nullable()->default(null)->comment('خاص')->change());
        }
    }
};
