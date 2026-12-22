<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ملفات الحالة: ملف الخروج هو ملف الإقرار القائم (أعمدة consent_*)، ويُضاف ملف الهوية وملف «أخرى».
 * وسند القبض على الممول (يُرفع عند تحديد «دفع المشروع»).
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['records' => ['identity', 'other'], 'financiers' => ['receipt']] as $table => $prefixes) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $prefixes) {
                foreach ($prefixes as $prefix) {
                    foreach ([
                        $prefix.'_path' => fn () => $blueprint->string($prefix.'_path')->nullable(),
                        $prefix.'_name' => fn () => $blueprint->string($prefix.'_name')->nullable(),
                        $prefix.'_uploaded_at' => fn () => $blueprint->timestamp($prefix.'_uploaded_at')->nullable(),
                        $prefix.'_uploaded_by' => fn () => $blueprint->unsignedBigInteger($prefix.'_uploaded_by')->nullable(),
                    ] as $column => $add) {
                        if (! Schema::hasColumn($table, $column)) {
                            $add();
                        }
                    }
                }
            });
        }
    }

    public function down(): void
    {
        foreach (['records' => ['identity', 'other'], 'financiers' => ['receipt']] as $table => $prefixes) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $prefixes) {
                foreach ($prefixes as $prefix) {
                    foreach (['_path', '_name', '_uploaded_at', '_uploaded_by'] as $suffix) {
                        if (Schema::hasColumn($table, $prefix.$suffix)) {
                            $blueprint->dropColumn($prefix.$suffix);
                        }
                    }
                }
            });
        }
    }
};
