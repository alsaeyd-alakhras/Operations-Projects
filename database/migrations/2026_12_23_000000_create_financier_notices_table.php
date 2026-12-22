<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** إشعارات الصرف وكشوف التحويل: ملفات اختيارية على الممول نفسه (لا على كل مريض). */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('financier_notices')) {
            return;
        }
        Schema::create('financier_notices', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('financier_id')->index();
            $table->string('path');
            $table->string('name');
            $table->unsignedBigInteger('uploaded_by')->nullable();
            $table->string('uploaded_by_name')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financier_notices');
    }
};
