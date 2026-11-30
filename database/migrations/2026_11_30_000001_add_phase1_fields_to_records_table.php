<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جهة الترشيح، ختم «تمت»، وملف الإقرار (خطة 2.8). إضافة فقط: كل الأعمدة nullable بلا قيم افتراضية
 * ولا مفاتيح خارجية (قاعدة السيرفر عُدلت يدوياً)، فالسجلات القديمة تبقى كما هي وجهة ترشيحها فارغة.
 */
return new class extends Migration
{
    public function up(): void
    {
        $columns = [
            'nomination_source' => fn (Blueprint $table) => $table->string('nomination_source')->nullable(),
            'done_at' => fn (Blueprint $table) => $table->timestamp('done_at')->nullable(),
            'done_by' => fn (Blueprint $table) => $table->unsignedBigInteger('done_by')->nullable(),
            'consent_path' => fn (Blueprint $table) => $table->string('consent_path')->nullable(),
            'consent_name' => fn (Blueprint $table) => $table->string('consent_name')->nullable(),
            'consent_uploaded_at' => fn (Blueprint $table) => $table->timestamp('consent_uploaded_at')->nullable(),
            'consent_uploaded_by' => fn (Blueprint $table) => $table->unsignedBigInteger('consent_uploaded_by')->nullable(),
        ];

        foreach ($columns as $name => $add) {
            if (! Schema::hasColumn('records', $name)) {
                Schema::table('records', function (Blueprint $table) use ($add) {
                    $add($table);
                });
            }
        }
    }

    public function down(): void
    {
        // لا حذف: قد تكون الأعمدة تحمل بيانات أُدخلت بعد الرفع.
    }
};
