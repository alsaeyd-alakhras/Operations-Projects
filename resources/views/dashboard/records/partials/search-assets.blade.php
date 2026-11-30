{{-- إعدادات (RecordsPage.config.search) وسكربت البحث في كل الصفحات --}}
@php
    $searchUser = auth()->user();
    $searchAllowed = $searchUser->allowedRecordColumns();
    $searchConfig = [
        'url' => route('records.search'),
        'minLength' => \App\Services\RecordSearch::MIN_TERM_LENGTH,
        // أعمدة التعريف المسموحة لهذا المستخدم: فلاترها وحدها تبحث في الصفحات الأخرى
        'columns' => array_values(array_filter(
            \App\Services\RecordSearch::IDENTITY_COLUMNS,
            fn (string $column) => $searchAllowed === null || in_array($column, $searchAllowed, true),
        )),
    ];
@endphp
@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records-search.css') }}">
@endpush
@push('scripts')
    <script>RecordsPage.config.search = @json($searchConfig);</script>
    <script src="{{ \App\Support\PublicAsset::url('js/records/search.js') }}"></script>
@endpush
