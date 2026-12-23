<?php

use App\Http\Controllers\BranchController;
use App\Http\Controllers\ColumnProfileController;
use App\Http\Controllers\DisbursementController;
use App\Http\Controllers\DoctorController;
use App\Http\Controllers\FinancierController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\KuwaitiCaseController;
use App\Http\Controllers\LogsController;
use App\Http\Controllers\RecordConsentController;
use App\Http\Controllers\RecordController;
use App\Http\Controllers\RecordFormController;
use App\Http\Controllers\RecordImportController;
use App\Http\Controllers\RecordLookupController;
use App\Http\Controllers\RecordSearchController;
use App\Http\Controllers\RecordStageController;
use App\Http\Controllers\UserController;
use Illuminate\Support\Facades\Route;


Route::group([
    'prefix'=> '',
    'middleware' => ['auth'],
], function () {
    Route::get('/', [HomeController::class, 'index'])->name('dashboard');
    Route::get('statistics', [HomeController::class, 'statistics'])->name('dashboard.statistics');

    Route::get('kuwaiti-cases/filter-options', [KuwaitiCaseController::class, 'filterOptions'])->name('kuwaiti-cases.filterOptions');
    Route::post('kuwaiti-cases/import', [KuwaitiCaseController::class, 'import'])->name('kuwaiti-cases.import');
    Route::post('kuwaiti-cases/export', [KuwaitiCaseController::class, 'export'])->name('kuwaiti-cases.export');
    Route::post('kuwaiti-cases/archive', [KuwaitiCaseController::class, 'archive'])->name('kuwaiti-cases.archive');
    Route::post('kuwaiti-cases/{kuwaiti_case}/management', [KuwaitiCaseController::class, 'management'])->name('kuwaiti-cases.management');
    Route::post('kuwaiti-cases/{kuwaiti_case}/done', [KuwaitiCaseController::class, 'done'])->name('kuwaiti-cases.done');
    Route::resource('kuwaiti-cases', KuwaitiCaseController::class)->except(['show']);

    // صرف الأطباء (المتحكم يفحص الصلاحيات)
    Route::post('disbursements/counts', [DisbursementController::class, 'counts'])->name('disbursements.counts');
    Route::post('disbursements/preview', [DisbursementController::class, 'preview'])->name('disbursements.preview');
    Route::post('disbursements/selectable', [DisbursementController::class, 'selectable'])->name('disbursements.selectable');
    Route::get('disbursements/{disbursement}/print', [DisbursementController::class, 'print'])->whereNumber('disbursement')->name('disbursements.print');
    Route::resource('disbursements', DisbursementController::class)->only(['index', 'store', 'show', 'edit', 'update', 'destroy'])->whereNumber('disbursement');

    // مسارات السجلات الثابتة تسبق مسارات records/{record}
    // الصفحات (صفحة «جديد» records.index ضمن resource أدناه) والتصدير والطباعة
    Route::get('records/nomination', [RecordController::class, 'nomination'])->name('records.nomination');
    Route::get('records/done', [RecordController::class, 'done'])->name('records.done');
    Route::get('records/completed', [RecordController::class, 'completed'])->name('records.completed');
    Route::get('records/rejected', [RecordController::class, 'rejected'])->name('records.rejected');
    Route::get('records/archived', [RecordController::class, 'archived'])->name('records.archived');
    Route::get('records/all', [RecordController::class, 'all'])->name('records.all');
    Route::get('records/stage-counts', [RecordController::class, 'stageCounts'])->name('records.stageCounts');
    Route::get('records/filter-options', [RecordController::class, 'filterOptions'])->name('records.filterOptions');
    Route::post('records/print', [RecordController::class, 'print'])->name('records.print');
    Route::post('records/export', [RecordController::class, 'export'])->name('records.export');

    // الانتقال بين الصفحات
    Route::post('records/archivedRow', [RecordStageController::class, 'archivedRow'])->name('records.archivedRow');
    Route::post('records/{record}/management', [RecordStageController::class, 'management'])->name('records.management');
    Route::post('records/{record}/done', [RecordStageController::class, 'markDone'])->name('records.markDone');
    Route::delete('records/{record}/done', [RecordStageController::class, 'unmarkDone'])->name('records.unmarkDone');

    // مساعدات النموذج
    Route::get('records/check-duplicate', [RecordLookupController::class, 'duplicate'])->name('records.checkDuplicate');
    Route::get('records/doctor-options', [RecordLookupController::class, 'doctors'])->name('records.doctorOptions');
    Route::get('records/organisations', [RecordLookupController::class, 'organisations'])->name('records.organisations.index');
    Route::post('records/organisations', [RecordLookupController::class, 'storeOrganisation'])->name('records.organisations.store');
    Route::get('records/organisations/check-number', [RecordLookupController::class, 'checkFinancierNumber'])->name('records.organisations.checkNumber');

    // ملف الإقرار
    Route::get('records/{record}/consent', [RecordConsentController::class, 'show'])->name('records.consent.show');
    Route::post('records/{record}/consent', [RecordConsentController::class, 'store'])->name('records.consent.store');
    Route::get('records/{record}/files', [RecordConsentController::class, 'index'])->name('records.files.index');
    Route::get('records/{record}/files/{type}', [RecordConsentController::class, 'show'])->name('records.files.show');
    Route::post('records/{record}/files/{type}', [RecordConsentController::class, 'store'])->name('records.files.store');

    // الاستيراد
    Route::get('records/import', [RecordImportController::class, 'page'])->name('records.import.page');
    Route::get('records/import/template', [RecordImportController::class, 'template'])->name('records.import.template');
    Route::post('records/import/preview', [RecordImportController::class, 'preview'])->name('records.import.preview');
    Route::post('records/import/confirm', [RecordImportController::class, 'confirm'])->name('records.import.confirm');
    Route::post('records/import', [RecordImportController::class, 'import'])->name('records.import');

    // البحث في كل الصفحات
    Route::get('records/search', [RecordSearchController::class, 'index'])->name('records.search');

    // الممولين
    Route::get('financiers/filter-options', [FinancierController::class, 'filterOptions'])->name('financiers.filterOptions');
    Route::post('financiers/export', [FinancierController::class, 'export'])->name('financiers.export');
    Route::get('financiers/orphans', [FinancierController::class, 'orphans'])->name('financiers.orphans');
    Route::post('financiers/orphans', [FinancierController::class, 'storeOrphan'])->name('financiers.orphans.store');
    Route::get('financiers/check-number', [FinancierController::class, 'checkNumber'])->name('financiers.checkNumber');
    Route::get('financiers/allocations', [FinancierController::class, 'allocations'])->name('financiers.allocations');
    Route::get('financiers/{financier}/attachment', [FinancierController::class, 'attachment'])->name('financiers.attachment');
    Route::post('financiers/{financier}/notices', [FinancierController::class, 'storeNotice'])->name('financiers.notices.store');
    Route::get('financiers/{financier}/notices/{notice}', [FinancierController::class, 'showNotice'])->name('financiers.notices.show');
    Route::delete('financiers/{financier}/notices/{notice}', [FinancierController::class, 'destroyNotice'])->name('financiers.notices.destroy');
    Route::get('financiers/{financier}/receipt', [FinancierController::class, 'receipt'])->name('financiers.receipt');
    Route::post('financiers/print', [FinancierController::class, 'print'])->name('financiers.print');
    Route::post('financiers/archive', [FinancierController::class, 'archive'])->name('financiers.archive');

    // أطباء يافا
    Route::post('doctors/merge', [DoctorController::class, 'merge'])->name('doctors.merge');
    Route::resource('doctors', DoctorController::class)->except(['show']);

    Route::get('logs', [LogsController::class, 'index'])->name('logs.index');


    // لا توجد صفحة عرض مفردة لهذه الموارد
    Route::resource('records', RecordController::class)->only(['index', 'destroy']);
    Route::resource('records', RecordFormController::class)->only(['create', 'store', 'edit', 'update']);
    Route::resource('financiers', FinancierController::class)->except(['show']);
    Route::resource('users', UserController::class)->except(['show']);

    Route::resources([
        'branches' => BranchController::class,
        'column-profiles' => ColumnProfileController::class,
    ]);
});
