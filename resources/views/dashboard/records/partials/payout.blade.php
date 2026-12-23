{{-- «تم التنفيذ»: شرائح الصرف، وشريط التحديد ونافذة الصرف لمن يحق له (public/js/records/disbursements.js). --}}
@php($mayDisburse = \App\Services\DisbursementService::userMayDisburse(auth()->user()))
<div class="rec-payout" data-year-label="{{ \App\Models\Record::defaultFromYear() ? \App\Models\Record::defaultFromYear().' وما بعد' : '' }}">
    <div class="rec-payout__chips" role="group" aria-label="حالة الصرف">
        @foreach (['all' => 'الكل'] + \App\Models\Record::PAYMENT_FILTERS as $key => $label)
            <button type="button" class="rec-payout__chip" data-payment="{{ $key }}" aria-pressed="false">{{ $label }} <b></b></button>
        @endforeach
    </div>
    <span class="rec-payout__scope d-none"></span>
    <span class="rec-payout__financier d-none">
        حالات الممول <b></b> (كل السنوات)
        <button type="button" class="rec-payout__financier-x" title="إزالة فلتر الممول" aria-label="إزالة فلتر الممول"><i class="fe fe-x"></i></button>
    </span>
    @if ($mayDisburse)
        <div class="rec-payout__actions">
            <button type="button" class="rec-btn" id="payoutSelectPage">تحديد الصفحة</button>
            <button type="button" class="rec-btn" id="payoutSelectAll">تحديد الكل <b></b></button>
            <button type="button" class="rec-btn d-none" id="payoutClear">إلغاء التحديد</button>
            <button type="button" class="rec-btn rec-btn--primary" id="payoutSelected" disabled>صرف المحدد (<b>0</b>)</button>
            <button type="button" class="rec-btn" id="payoutFilter">صرف كل المطابق للفلتر</button>
            <button type="button" class="rec-btn" id="payoutPaste">لصق أرقام هويات</button>
        </div>
    @endif
</div>

@if ($mayDisburse)
    <div class="modal fade rec-dialog" id="payoutModal" tabindex="-1" role="dialog" aria-labelledby="payoutModalTitle" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable" role="document">
            <div class="modal-content">
                <div class="rec-form__head">
                    <h5 class="rec-form__title" id="payoutModalTitle">تسجيل صرف للأطباء</h5>
                    <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
                </div>
                <div class="modal-body rec-dialog__body">
                    <div id="payoutPasteStep" class="d-none">
                        <label for="payoutPatients">أرقام الهويات (رقم في كل سطر، أو عمود منسوخ من Excel)</label>
                        <textarea id="payoutPatients" class="rec-dialog__input" rows="8" dir="ltr"></textarea>
                    </div>
                    <p class="rec-dialog__error d-none" id="payoutError" role="alert"></p>
                    <div id="payoutPreview" class="d-none"></div>
                    <div id="payoutFields" class="rec-payout__fields d-none">
                        <label for="payoutDate">تاريخ الصرف</label>
                        <input type="date" id="payoutDate" class="rec-dialog__input" value="{{ now()->format('Y-m-d') }}" max="{{ now()->format('Y-m-d') }}" required>
                        <label for="payoutNotes">ملاحظة (اختيارية)</label>
                        <textarea id="payoutNotes" class="rec-dialog__input" rows="2" maxlength="2000"></textarea>
                    </div>
                </div>
                <div class="rec-form__foot">
                    <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                    <button type="button" class="rec-btn rec-btn--primary d-none" id="payoutCheck">معاينة</button>
                    <button type="button" class="rec-btn rec-btn--primary d-none" id="payoutConfirm">تأكيد الصرف</button>
                </div>
            </div>
        </div>
    </div>
@endif
