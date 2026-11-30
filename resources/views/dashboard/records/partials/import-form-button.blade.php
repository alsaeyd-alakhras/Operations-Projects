{{-- زر الاستيراد الحالي في ذيل نافذة السجل --}}
@can('import','App\\Models\Record')
@if (!auth()->user()->isBranchUser())
<button type="button" class="rec-btn" id="import_excel_btn"><i class="fe fe-upload"></i> رفع ملف اكسيل</button>
@endif
@endcan
