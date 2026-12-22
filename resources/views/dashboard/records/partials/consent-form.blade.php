{{-- ملف الإقرار داخل نافذة السجل (صف «ملاحظات وحالة»). يملؤه consent.js عند form:filled. --}}
@php
    $consentUser = auth()->user();
    $consentCanView = \App\Models\Record::userCanViewConsent($consentUser);
    $consentCanUpload = ! $consentUser->isBranchUser()
        && $consentUser->can('view', \App\Models\Record::class)
        && ($consentUser->can('consent', \App\Models\Record::class) || $consentUser->can('done', \App\Models\Record::class));
@endphp
@if ($consentCanView || $consentCanUpload)
<div class="form-group col-12" id="consentField" style="display: none;">
    @if ($consentCanUpload)
        <label for="consentFormFile">ملف الخروج <small>(إلزامي عند «تمت»)</small></label>
    @else
        <label>ملف الخروج</label>
    @endif
    <div class="rec-consent-box">
        <div class="rec-consent-box__current" id="consentFormCurrent">
            <span class="rec-consent-box__status" id="consentFormStatus"></span>
            <a class="rec-consent__open" id="consentFormOpen" target="_blank" rel="noopener"><i class="fe fe-external-link" aria-hidden="true"></i> فتح الملف</a>
        </div>
        @if ($consentCanUpload)
            <div id="consentFormUpload">
                <input type="file" id="consentFormFile" class="rec-consent-input" aria-describedby="consentFormHint consentFormMessage"
                    accept=".{{ implode(',.', \App\Http\Controllers\RecordConsentController::EXTENSIONS) }}">
                <small class="rec-consent-box__hint" id="consentFormHint"></small>
            </div>
        @endif
        <div class="rec-consent-box__message" id="consentFormMessage" role="status" aria-live="polite"></div>
    </div>
</div>
@endif
