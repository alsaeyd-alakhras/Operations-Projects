{{-- إعدادات (RecordsPage.config.consent) وسكربت ملف الإقرار. لا يُحمّل لمن لا يرى الملف ولا يرفعه (ومنهم الفروع). --}}
@php
    // @json لا يقبل مصفوفة متعددة الأسطر، فتُجهز هنا
    $consentUser = auth()->user();
    $consentCanView = \App\Models\Record::userCanViewConsent($consentUser);
    $consentCanUpload = ! $consentUser->isBranchUser()
        && $consentUser->can('view', \App\Models\Record::class)
        && ($consentUser->can('consent', \App\Models\Record::class) || $consentUser->can('done', \App\Models\Record::class));
    $consentConfig = [
        'canView' => $consentCanView,
        'canUpload' => $consentCanUpload,
        'maxBytes' => \App\Http\Controllers\RecordConsentController::MAX_BYTES,
        'serverMaxBytes' => \App\Http\Controllers\RecordConsentController::uploadLimit(),
        'extensions' => \App\Http\Controllers\RecordConsentController::EXTENSIONS,
        'storeUrl' => $consentCanUpload ? route('records.consent.store', ':id') : null,
        'fileUrl' => $consentCanUpload ? route('records.files.store', [':id', ':type']) : null,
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

@if ($consentCanView)
    {{-- نافذة الملفات الصغيرة: تُملأ من records/{id}/files عند الضغط على عمود «الملفات» (consent.js) --}}
    <div class="modal fade rec-dialog" id="filesModal" tabindex="-1" role="dialog" aria-labelledby="filesModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="rec-form__head">
                    <h5 class="rec-form__title" id="filesModalTitle">ملفات الحالة</h5>
                    <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
                </div>
                <div class="rec-dialog__body">
                    <p class="rec-dialog__text" id="filesModalName"></p>
                    <div id="filesModalList" class="rec-files"></div>
                    <p class="rec-files__done d-none" id="filesModalDone"></p>
                    <p class="rec-dialog__error d-none" id="filesModalError" role="alert"></p>
                </div>
            </div>
        </div>
    </div>
@endif
