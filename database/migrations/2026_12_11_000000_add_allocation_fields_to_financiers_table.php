<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** نوع الممول وربطه بالتخصيص (السنة + رقم الموازنة) ومرفقه. الموجودون كلهم «خارجي». */
    public function up(): void
    {
        Schema::table('financiers', function (Blueprint $table) {
            $table->string('type', 20)->default('external');
            $table->unsignedSmallInteger('allocation_year')->nullable();
            $table->unsignedInteger('allocation_number')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            // تخصيص واحد لا يُربط بممولين
            $table->unique(['allocation_year', 'allocation_number'], 'financiers_allocation_unique');
        });
    }

    public function down(): void
    {
        Schema::table('financiers', function (Blueprint $table) {
            $table->dropUnique('financiers_allocation_unique');
            $table->dropColumn(['type', 'allocation_year', 'allocation_number', 'attachment_path', 'attachment_name']);
        });
    }
};
