<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** سبب إغلاق الحالة (الأرشيف = «مغلقة»)، ودفعات الصرف للأطباء. */
    public function up(): void
    {
        Schema::create('disbursements', function (Blueprint $table) {
            $table->id();
            $table->date('paid_on');
            $table->unsignedInteger('cases_count')->default(0);
            $table->unsignedBigInteger('total')->default(0);
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('user_name')->nullable();
            $table->timestamps();
        });

        Schema::table('records', function (Blueprint $table) {
            $table->string('closure_reason', 30)->nullable();
            $table->text('closure_notes')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->unsignedBigInteger('disbursement_id')->nullable()->index();
            $table->unsignedBigInteger('paid_amount')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('records', function (Blueprint $table) {
            $table->dropColumn(['closure_reason', 'closure_notes', 'closed_at', 'closed_by', 'disbursement_id', 'paid_amount']);
        });
        Schema::dropIfExists('disbursements');
    }
};
