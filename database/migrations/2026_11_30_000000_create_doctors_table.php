<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** قائمة أطباء يافا (خطة الدفعة الأولى 2.3 و2.8). records.doctor يبقى نصاً ولا يتغير. */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('doctors')) {
            return;
        }

        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('name_normalized')->unique();
            $table->json('aliases')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('doctors');
    }
};
