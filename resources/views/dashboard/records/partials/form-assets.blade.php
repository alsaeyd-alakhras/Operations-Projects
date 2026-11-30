{{-- إعدادات وسكربت نافذة السجل (public/js/records/form.js) --}}
@php
    // @json لا يقبل مصفوفة متعددة الأسطر، فتُجهز هنا
    $formConfig = [
        'urls' => [
            'create' => route('records.create'),
            'store' => route('records.store'),
            'edit' => route('records.edit', ':id'),
            'update' => route('records.update', ':id'),
        ],
    ];
@endphp
@push('scripts')
    <script>RecordsPage.config.form = @json($formConfig);</script>
    <script src="{{ asset('js/records/form.js') }}"></script>
@endpush
