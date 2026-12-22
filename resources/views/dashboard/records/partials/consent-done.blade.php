{{-- ملفات «تمت» داخل نافذة التأكيد: ملف الخروج إلزامي، والهوية وأخرى اختياريان. لأصحاب records.consent أو «تمت». --}}
@php
    $consentUser = auth()->user();
    $consentCanUpload = ! $consentUser->isBranchUser()
        && $consentUser->can('view', \App\Models\Record::class)
        && ($consentUser->can('consent', \App\Models\Record::class) || $consentUser->can('done', \App\Models\Record::class));
    $accept = '.'.implode(',.', \App\Http\Controllers\RecordConsentController::EXTENSIONS);
@endphp
@if ($consentCanUpload)
<div class="rec-consent-box rec-consent-box--dialog" id="consentDone">
    <label class="rec-consent-box__title" for="consentDoneFile">ملف الخروج <small class="rec-consent-required">(إلزامي)</small></label>
    <div class="rec-consent-box__current" id="consentDoneCurrent">
        <span class="rec-consent-box__status">يوجد ملف خروج مرفوع، واختيار ملف جديد يستبدله.</span>
        <a class="rec-consent__open" id="consentDoneOpen" target="_blank" rel="noopener"><i class="fe fe-external-link" aria-hidden="true"></i> فتح الملف</a>
    </div>
    <input type="file" id="consentDoneFile" class="rec-consent-input" aria-describedby="consentDoneHint consentDoneMessage" accept="{{ $accept }}">
    <button type="button" class="rec-consent-clear" id="consentDoneClear">إزالة الملف المختار</button>

    <label class="rec-consent-box__title mt-3" for="consentDoneIdentity">ملف الهوية <small>(اختياري)</small></label>
    <input type="file" id="consentDoneIdentity" class="rec-consent-input" accept="{{ $accept }}">

    <label class="rec-consent-box__title mt-3" for="consentDoneOther">أخرى <small>(اختياري)</small></label>
    <input type="file" id="consentDoneOther" class="rec-consent-input" accept="{{ $accept }}">

    <small class="rec-consent-box__hint" id="consentDoneHint">PDF أو صورة أو مستند Word. لا تُحدد «تمت العملية» قبل رفع ملف الخروج، ويُسجَّل اسم من رفع كل ملف.</small>
    <div class="rec-consent-box__message" id="consentDoneMessage" role="status" aria-live="polite"></div>
</div>
@endif
