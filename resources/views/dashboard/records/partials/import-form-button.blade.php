{{-- رابط صفحة الاستيراد في ذيل نافذة السجل، على صفحة «جديد» فقط --}}
@if (($page ?? null) === 'index')
    @can('import','App\\Models\Record')
    @if (!auth()->user()->isBranchUser())
    <a class="rec-btn" id="import_excel_btn" href="{{ route('records.import.page') }}"><i class="fe fe-upload"></i> رفع ملف اكسيل</a>
    @endif
    @endcan
@endif
