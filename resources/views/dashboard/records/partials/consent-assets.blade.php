{{-- إعدادات (RecordsPage.config.consent) وسكربت ملف الإقرار. لا يُحمّل لمن لا يرى الملف ولا يرفعه (ومنهم الفروع). --}}
@php
    // @json لا يقبل مصفوفة متعددة الأسطر، فتُجهز هنا
    $consentUser = auth()->user();
    $consentCanView = \App\Models\Record::userCanViewConsent($consentUser);
    $consentCanUpload = ! $consentUser->isBranchUser()
        && $consentUser->can('view', \App\Models\Record::class)
        && $consentUser->can('consent', \App\Models\Record::class);
    $consentConfig = [
        'canView' => $consentCanView,
        'canUpload' => $consentCanUpload,
        'maxBytes' => \App\Http\Controllers\RecordConsentController::MAX_BYTES,
        'serverMaxBytes' => \App\Http\Controllers\RecordConsentController::uploadLimit(),
        'extensions' => \App\Http\Controllers\RecordConsentController::EXTENSIONS,
        'storeUrl' => $consentCanUpload ? route('records.consent.store', ':id') : null,
    ];
@endphp
@if ($consentCanView || $consentCanUpload)
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records-consent.css') }}">
    @endpush
    @push('scripts')
        <script>RecordsPage.config.consent = @json($consentConfig);</script>
        <script src="{{ \App\Support\PublicAsset::url('js/records/consent.js') }}"></script>
    @endpush
@endif
