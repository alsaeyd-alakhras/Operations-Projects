{{-- أزرار الشريط العلوي لصفحة السجلات. $page = index | archived --}}
@if ($page === 'index')
    @can('create','App\\Models\Record')
    @if (!auth()->user()->isBranchUser())
    <li class="nav-item mx-1 d-flex align-items-center"><button type="button" class="rec-tool rec-tool--icon rec-tool--primary" id="createNew" title="إضافة سجل" aria-label="إضافة سجل"><i class="fe fe-plus"></i></button></li>
    @endif
    @endcan
@endif
@include('dashboard.records.partials.import-nav')
<li class="nav-item dropdown mx-1 d-flex align-items-center">
    <button class="rec-tool rec-tool--icon" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="بحث" aria-label="بحث">
        <i class="fe fe-search"></i><span class="records-search-active d-none"></span>
    </button>
    <div class="dropdown-menu dropdown-menu-right rec-menu records-search-menu">
        <label for="records-year">السنة</label>
        <select id="records-year" class="form-control">
            @if (\App\Models\Record::defaultFromYear() && ! in_array($stage, \App\Models\Record::ALL_YEARS_STAGES, true))
                <option value="{{ \App\Models\Record::YEAR_RECENT }}" selected>{{ \App\Models\Record::defaultFromYear() }} وما بعد</option>
            @endif
            <option value="all">الكل</option>
            @foreach ($years as $year)
                <option value="{{ $year }}">{{ $year }}</option>
            @endforeach
        </select>
        <label for="records-q">بحث عام</label>
        <input id="records-q" type="search" class="form-control" placeholder="اسم، هوية، جوال، عملية، طبيب..." autocomplete="off">
        <button type="button" id="records-search-apply" class="rec-btn rec-btn--primary w-100"><i class="fe fe-search"></i> بحث</button>
    </div>
</li>
@canany(['export','exportexcel'],'App\\Models\Record')
<li class="nav-item dropdown mx-1 d-flex align-items-center">
    <button class="rec-tool rec-tool--icon" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="تصدير" aria-label="تصدير"><i class="fe fe-download"></i></button>
    <div class="dropdown-menu dropdown-menu-right rec-menu">
        @can('export','App\\Models\Record')
        <button class="dropdown-item" id="print-report"><i class="fe fe-printer"></i> تقرير PDF</button>
        @endcan
        @can('exportexcel','App\\Models\Record')
        <button class="dropdown-item" id="excel-export"><i class="fe fe-file-text"></i> ملف Excel</button>
        @endcan
    </div>
</li>
@endcanany
<li class="nav-item mx-1 d-flex align-items-center">
    <button type="button" class="rec-tool rec-tool--icon" id="records-search-reset" title="مسح الفلاتر" aria-label="مسح الفلاتر"><i class="fe fe-rotate-ccw"></i></button>
</li>
<li class="nav-item mx-1 d-flex align-items-center">
    <button type="button" class="rec-tool rec-tool--icon" id="refreshData" title="تحديث" aria-label="تحديث"><i class="fe fe-refresh-ccw"></i></button>
</li>
