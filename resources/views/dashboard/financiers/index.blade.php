{{-- جدول الممولين (خطة 2.7): مكون records-table.js المشترك، والأعمدة في public/js/financiers/index.js --}}
@php
    $financierUser = auth()->user();
    $may = fn (string $ability) => $financierUser->can($ability, \App\Models\Financier::class);
    $pageConfig = [
        'archived' => $archived,
        'types' => \App\Models\Financier::TYPES,
        'userId' => (int) $financierUser->id,
        'showsCosts' => $showsCosts,
        'languageUrl' => asset('files/Arabic.json'),
        'can' => [
            'update' => $may('update'),
            'delete' => $may('delete'),
            'print' => $may('print'),
            // تقرير حالات ممول واحد يعرض بيانات المرضى
            'printCases' => $may('print') && $financierUser->can('view', \App\Models\Record::class),
            'disburse' => \App\Services\DisbursementService::userMayDisburse($financierUser)
                && (is_null($recordColumns = $financierUser->allowedRecordColumns()) || in_array('financier_number', $recordColumns, true)),
        ],
        'urls' => [
            'index' => route('financiers.index', $archived ? ['archive' => 1] : []),
            'filterOptions' => route('financiers.filterOptions'),
            'edit' => route('financiers.edit', ':id'),
            'destroy' => route('financiers.destroy', ':id'),
            'done' => route('records.done'),
        ],
    ];
@endphp
<x-front-layout>
    @push('styles')
        <link rel="stylesheet" href="{{ asset('css/datatable/jquery.dataTables.min.css') }}">
        <link rel="stylesheet" href="{{ asset('css/datatable/dataTables.bootstrap4.css') }}">
        <link rel="stylesheet" href="{{ asset('css/datatable/dataTables.dataTables.css') }}">
        <link rel="stylesheet" href="{{ asset('css/datatable/buttons.dataTables.css') }}">

        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/stickyTable.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/style.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/datatableIndex.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/financiers.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    <x-slot:extra_nav>
        @if (!$archived)
            @can('create', 'App\\Models\Financier')
                <li class="nav-item mx-1 d-flex align-items-center"><a class="rec-tool rec-tool--icon rec-tool--primary" href="{{ route('financiers.create') }}" title="إضافة ممول" aria-label="إضافة ممول"><i class="fe fe-plus"></i></a></li>
            @endcan
        @endif
        <li class="nav-item dropdown mx-1 d-flex align-items-center">
            <button class="rec-tool rec-tool--icon" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="بحث" aria-label="بحث">
                <i class="fe fe-search"></i><span class="records-search-active d-none"></span>
            </button>
            <div class="dropdown-menu dropdown-menu-right rec-menu records-search-menu">
                <label for="records-q">بحث عام</label>
                <input id="records-q" type="search" class="form-control" placeholder="رقم، اسم، مرحلة، مدير، مبلغ..." autocomplete="off">
                <button type="button" id="records-search-apply" class="rec-btn rec-btn--primary w-100"><i class="fe fe-search"></i> بحث</button>
            </div>
        </li>
        @can('print', 'App\\Models\Financier')
            <li class="nav-item dropdown mx-1 d-flex align-items-center">
                <button class="rec-tool rec-tool--icon" type="button" data-toggle="dropdown" aria-haspopup="true" aria-expanded="false" title="طباعة وتصدير" aria-label="طباعة وتصدير"><i class="fe fe-download"></i></button>
                <div class="dropdown-menu dropdown-menu-right rec-menu">
                    <button type="button" class="dropdown-item" id="print-report"><i class="fe fe-printer"></i> تقرير PDF</button>
                    <button type="button" class="dropdown-item" id="excel-export"><i class="fe fe-file-text"></i> ملف Excel</button>
                </div>
            </li>
        @endcan
        <li class="nav-item mx-1 d-flex align-items-center">
            <button type="button" class="rec-tool rec-tool--icon" id="records-search-reset" title="مسح الفلاتر" aria-label="مسح الفلاتر"><i class="fe fe-rotate-ccw"></i></button>
        </li>
        <li class="nav-item mx-1 d-flex align-items-center">
            <button type="button" class="rec-tool rec-tool--icon" id="refreshData" title="تحديث" aria-label="تحديث"><i class="fe fe-refresh-ccw"></i></button>
        </li>
    </x-slot:extra_nav>

    <div class="records-page fin-page">
        @include('dashboard.financiers._tabs', ['tab' => $archived ? 'archived' : 'current'])
        <div class="rec-card">
            <div class="rec-table-scroll">
                {{-- ترتيب خلايا thead و tfoot يطابق مصفوفة الأعمدة في public/js/financiers/index.js --}}
                <table id="records-table" class="table table-striped table-hover sticky" style="width:100%">
                    <thead>
                    <tr>
                        <th class="text-white text-center" data-label="الترقيم">#</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'financier_number', 'label' => 'رقم الممول', 'type' => 'list'])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'allocation_number', 'label' => 'رقم التخصيص', 'type' => 'list'])</th>
                        <th class="sticky">@include('dashboard.records._th-filter', ['col' => 'name', 'label' => 'اسم الممول', 'type' => 'list'])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'type', 'label' => 'النوع', 'type' => 'enum', 'options' => \App\Models\Financier::TYPES, 'emptyOption' => false])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'stage', 'label' => 'المرحلة', 'type' => 'list'])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'maneger_name', 'label' => 'المدير', 'type' => 'list'])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'amount_ils', 'label' => 'المبلغ ش', 'type' => 'list'])</th>
                        @if ($showsCosts)
                            <th>@include('dashboard.records._th-filter', ['col' => 'cost_total', 'label' => 'التكاليف ش', 'type' => 'list', 'emptyOption' => false])</th>
                            <th>@include('dashboard.records._th-filter', ['col' => 'remaining', 'label' => 'المتبقي ش', 'type' => 'list'])</th>
                        @endif
                        <th>@include('dashboard.records._th-filter', ['col' => 'number_cases', 'label' => 'عدد الحالات', 'type' => 'list'])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'registered_cases', 'label' => 'الحالات المسجلة', 'type' => 'list', 'emptyOption' => false])</th>
                        <th>@include('dashboard.records._th-filter', ['col' => 'done_cases', 'label' => 'الحالات المنفذة', 'type' => 'list', 'emptyOption' => false])</th>
                        @foreach (\App\Models\Financier::FLAGS as $flag => $flagLabel)
                            <th>@include('dashboard.records._th-filter', ['col' => $flag, 'label' => $flagLabel, 'type' => 'bool', 'emptyOption' => false])</th>
                        @endforeach
                        <th class="rec-actions">إجراءات</th>
                    </tr>
                    </thead>
                    <tfoot>
                    <tr>
                        <td class="text-white opacity-8 text-center" id="count_records" title="عدد الممولين"></td>
                        <td></td>
                        <td></td>
                        <td class="sticky text-right">المجموع</td>
                        <td></td>
                        <td></td>
                        <td></td>
                        <td class="text-white rec-num" id="total_amount_ils"></td>
                        @if ($showsCosts)
                            <td class="text-white rec-num" id="total_cost_total"></td>
                            <td class="text-white rec-num" id="total_remaining"></td>
                        @endif
                        <td class="text-white rec-num" id="total_number_cases"></td>
                        <td class="text-white rec-num" id="total_registered_cases"></td>
                        <td class="text-white rec-num" id="total_done_cases"></td>
                        @foreach (\App\Models\Financier::FLAGS as $flag => $flagLabel)
                            <td></td>
                        @endforeach
                        <td class="rec-actions"></td>
                    </tr>
                    </tfoot>
                </table>
            </div>
        </div>

        {{-- نماذج إجراءات الصف: يملؤها السكربت، وكل نموذج يظهر لصاحب صلاحيته فقط --}}
        @can('update', 'App\\Models\Financier')
            <form id="finArchiveForm" action="{{ route('financiers.archive') }}" method="post" hidden>
                @csrf
                <input type="hidden" name="id">
            </form>
        @endcan
        @can('delete', 'App\\Models\Financier')
            <form id="finDeleteForm" method="post" hidden>
                @csrf
                @method('delete')
            </form>
        @endcan
        @can('print', 'App\\Models\Financier')
            <form id="finPrintSingleForm" action="{{ route('financiers.print') }}" method="post" target="_blank" hidden>
                @csrf
                <input type="hidden" name="type" value="single">
                <input type="hidden" name="id">
            </form>
            <form id="exportExcelForm" action="{{ route('financiers.export') }}" method="post" target="_blank" hidden>
                @csrf
            </form>
            <div class="modal fade rec-modal fin-modal" id="printReport" tabindex="-1" role="dialog" aria-labelledby="printReportTitle" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered" role="document">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h5 class="modal-title" id="printReportTitle">طباعة تقرير الممولين</h5>
                            <button type="button" class="close" data-dismiss="modal" aria-label="إغلاق"><span aria-hidden="true">&times;</span></button>
                        </div>
                        <form action="{{ route('financiers.print') }}" method="post" target="_blank">
                            @csrf
                            <input type="hidden" name="type" value="all">
                            <div class="modal-body">
                                سيُطبع {{ $archived ? 'أرشيف الممولين' : 'الممولون الحاليون' }} المطابقون للبحث والفلاتر الحالية.
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                                <button type="submit" class="rec-btn rec-btn--primary"><i class="fe fe-printer"></i> طباعة</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        @endcan
    </div>

    @push('scripts')
        <script src="{{ asset('js/datatable/jquery.dataTables.min.js') }}"></script>
        <script src="{{ asset('js/datatable/dataTables.js') }}"></script>
        <script src="{{ \App\Support\PublicAsset::url('js/records-table.js') }}"></script>
        <script>window.FinancierPage = @json($pageConfig);</script>
        <script src="{{ \App\Support\PublicAsset::url('js/financiers/index.js') }}"></script>
    @endpush
</x-front-layout>
