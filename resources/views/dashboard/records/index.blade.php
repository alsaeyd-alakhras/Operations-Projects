{{--
    صفحة جدول السجلات لمرحلة واحدة. المالك: متحكم الصفحات والمسار.
    $stage = مفتاح المرحلة (Record::STAGES)، و$page = index (صفحة «جديد») | nomination | done | rejected | archived.
    الأجزاء في partials/ لكل ميزة ملفها (docs/phase1-contracts.md).
--}}
@php
    $recordUser = auth()->user();
    $may = fn (string $ability) => $recordUser->can($ability, \App\Models\Record::class);
    $pageConfig = [
        'page' => $page,
        'stage' => $stage,
        'archived' => $stage === \App\Models\Record::STAGE_ARCHIVED ? 1 : 0,
        'userId' => (int) $recordUser->id,
        'isBranchUser' => $recordUser->isBranchUser(),
        'csrf' => csrf_token(),
        'languageUrl' => asset('files/Arabic.json'),
        'defaultHidden' => $recordUser->defaultHiddenRecordColumns(),
        'canFinancial' => $may('financial'),
        'can' => [
            'update' => $may('update'),
            'delete' => $may('delete'),
            'archived' => $may('archived'),
            'management' => $may('management'),
            'done' => $may('done') && ! $recordUser->isBranchUser(),
            'viewArchive' => $may('archive'),
        ],
        'urls' => [
            'index' => route(\App\Models\Record::STAGE_ROUTES[$stage]),
            'stageCounts' => route('records.stageCounts'),
            'filterOptions' => route('records.filterOptions'),
            'destroy' => route('records.destroy', ':id'),
            'archivedRow' => route('records.archivedRow'),
            'management' => route('records.management', ':id'),
            'markDone' => route('records.markDone', ':id'),
            'unmarkDone' => route('records.unmarkDone', ':id'),
        ],
    ];
    if (! is_null($recordUser->allowedRecordColumns())) {
        $pageConfig['allowedColumns'] = $recordUser->allowedRecordColumns();
    }
@endphp
<x-front-layout>
    @push('styles')
        <!-- DataTables CSS -->
        <link rel="stylesheet" href="{{asset('css/datatable/jquery.dataTables.min.css')}}">
        <link rel="stylesheet" href="{{asset('css/datatable/dataTables.bootstrap4.css')}}">
        <link rel="stylesheet" href="{{asset('css/datatable/dataTables.dataTables.css')}}">
        <link rel="stylesheet" href="{{asset('css/datatable/buttons.dataTables.css')}}">


        <link id="stickyTableLight" rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/stickyTable.css') }}">
        <link id="stickyTableDark" rel="stylesheet" href="{{ asset('css/stickyTableDark.css') }}" disabled>
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/style.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/datatableIndex.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
    @endpush
    <x-slot:extra_nav>
        @include('dashboard.records.partials.toolbar')
    </x-slot:extra_nav>
    <div class="records-page" data-stage="{{ $stage }}">
        @include('dashboard.records.partials.tabs')
        @include('dashboard.records.partials.search-panel')
        <div class="rec-card">
            <div class="rec-table-scroll">@include('dashboard.records.partials.table')</div>
        </div>
        @include('dashboard.records.partials.form-modal')
        @include('dashboard.records.partials.import-modal')
        @include('dashboard.records.partials.dialogs')
        @include('dashboard.records.partials.done-modal')
    </div>

    @push('scripts')
        <!-- DataTables JS -->
        <script src="{{asset('js/datatable/jquery.dataTables.min.js')}}"></script>
        <script src="{{asset('js/datatable/dataTables.js')}}"></script>
        <script src="{{ \App\Support\PublicAsset::url('js/records-table.js') }}"></script>
        <script src="{{ \App\Support\PublicAsset::url('js/records/core.js') }}"></script>
        <script>RecordsPage.config = @json($pageConfig);</script>
        <script src="{{ \App\Support\PublicAsset::url('js/records/table.js') }}"></script>
        <script src="{{ \App\Support\PublicAsset::url('js/records/stages.js') }}"></script>
    @endpush
    {{-- سكربتات الميزات: تُحمّل قبل جاهزية الصفحة، فيمكنها تسجيل أعمدة ومستمعين --}}
    @include('dashboard.records.partials.form-assets')
    @include('dashboard.records.partials.consent-assets')
    @include('dashboard.records.partials.import-assets')
    @include('dashboard.records.partials.search-assets')
</x-front-layout>
