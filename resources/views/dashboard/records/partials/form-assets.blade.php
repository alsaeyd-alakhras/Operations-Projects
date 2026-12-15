{{-- إعدادات وسكربت نافذة السجل (public/js/records/form.js) --}}
@php
    // @json لا يقبل مصفوفة متعددة الأسطر، فتُجهز هنا
    $formUser = auth()->user();
    $formColumns = $formUser->allowedRecordColumns();
    $formMay = fn (string $column) => ! $formUser->isBranchUser() && ($formColumns === null || in_array($column, $formColumns, true));
    $formMayFinancier = $formMay('financier_number') && $formUser->can('financierNumber', \App\Models\Record::class);
    $formConfig = [
        'urls' => [
            'create' => route('records.create'),
            'store' => route('records.store'),
            'edit' => route('records.edit', ':id'),
            'update' => route('records.update', ':id'),
            'checkDuplicate' => route('records.checkDuplicate'),
            'doctorOptions' => route('records.doctorOptions'),
            'organisations' => route('records.organisations.index'),
            'storeOrganisation' => route('records.organisations.store'),
            'checkNumber' => route('records.organisations.checkNumber'),
        ],
        'required' => \App\Support\RecordRules::REQUIRED,
        'institution' => \App\Models\Record::SOURCE_INSTITUTION,
        'isSuperAdmin' => (bool) $formUser->super_admin,
        'canDate' => $formUser->can('date', \App\Models\Record::class),
        'canDoctors' => $formMay('doctor'),
        'canCheckDuplicate' => $formMay('patient_ID'),
        'canOrganisations' => $formMayFinancier,
        'canAddOrganisation' => $formMayFinancier && $formMay('financier'),
    ];
@endphp
@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records-form.css') }}">
@endpush
@push('scripts')
    <script>RecordsPage.config.form = @json($formConfig);</script>
    <script src="{{ \App\Support\PublicAsset::url('js/records/form.js') }}"></script>
@endpush
