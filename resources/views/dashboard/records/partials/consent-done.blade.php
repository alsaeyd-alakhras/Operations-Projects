{{-- خانة إرفاق الإقرار الاختيارية داخل نافذة تأكيد «تمت»، لأصحاب records.consent فقط. --}}
@php
    $consentUser = auth()->user();
    $consentCanUpload = ! $consentUser->isBranchUser()
        && $consentUser->can('view', \App\Models\Record::class)
        && $consentUser->can('consent', \App\Models\Record::class);
@endphp
@if ($consentCanUpload)
<div class="rec-consent-box rec-consent-box--dialog" id="consentDone">
    <label class="rec-consent-box__title" for="consentDoneFile">إرفاق ملف الإقرار <small>(اختياري)</small></label>
    <div class="rec-consent-box__current" id="consentDoneCurrent">
        <span class="rec-consent-box__status">يوجد ملف مرفوع، واختيار ملف جديد يستبدله.</span>
        <a class="rec-consent__open" id="consentDoneOpen" target="_blank" rel="noopener"><i class="fe fe-external-link" aria-hidden="true"></i> فتح الملف</a>
    </div>
    <input type="file" id="consentDoneFile" class="rec-consent-input" aria-describedby="consentDoneHint consentDoneMessage"
        accept=".{{ implode(',.', \App\Http\Controllers\RecordConsentController::EXTENSIONS) }}">
    <small class="rec-consent-box__hint" id="consentDoneHint">PDF أو صورة أو مستند Word. يمكنك التأكيد دون إرفاق ملف ورفعه لاحقاً.</small>
    <button type="button" class="rec-consent-clear" id="consentDoneClear">إزالة الملف المختار</button>
    <div class="rec-consent-box__message" id="consentDoneMessage" role="status" aria-live="polite"></div>
</div>
@endif
