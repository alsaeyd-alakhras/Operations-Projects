{{--
    نافذة تأكيد «تمت» وإلغائها (public/js/records/stages.js).
    سطر التضمين داخل .rec-done-extra لخانة إرفاق الإقرار الاختيارية؛ يظهر عند التأكيد فقط وليس عند الإلغاء.
    بيانات الصف: $('#doneModal').data('rec') = {id, row, mode: 'mark'|'undo'} قبل show.bs.modal.
--}}
<div class="modal fade rec-dialog" id="doneModal" tabindex="-1" role="dialog" aria-labelledby="doneModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="rec-form__head">
                <h5 class="rec-form__title" id="doneModalTitle">تأكيد تنفيذ العملية</h5>
                <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
            </div>
            <div class="rec-dialog__body">
                <p class="rec-dialog__text" id="doneModalText"></p>
                <dl class="rec-dialog__facts">
                    <dt>المريض</dt><dd id="doneModalName"></dd>
                    <dt class="rec-done-operation">العملية</dt><dd class="rec-done-operation" id="doneModalOperation"></dd>
                </dl>
                <div class="rec-done-extra">
                    @include('dashboard.records.partials.consent-done')
                </div>
                <p class="rec-dialog__error d-none" id="doneModalError" role="alert"></p>
            </div>
            <div class="rec-form__foot">
                <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                <button type="button" class="rec-btn rec-btn--primary" id="doneModalConfirm">تأكيد</button>
            </div>
        </div>
    </div>
</div>
