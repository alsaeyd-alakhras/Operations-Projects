{{-- «إغلاق الحالة» (public/js/records/stages.js): السبب إلزامي، والملاحظة إلزامية مع «أخرى». --}}
<div class="modal fade rec-dialog" id="closeModal" tabindex="-1" role="dialog" aria-labelledby="closeModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <form id="closeForm" novalidate>
                <div class="rec-form__head">
                    <h5 class="rec-form__title" id="closeModalTitle">إغلاق الحالة</h5>
                    <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق النافذة"><i class="fe fe-x"></i></button>
                </div>
                <div class="rec-dialog__body">
                    <p class="rec-dialog__text">المريض: <strong id="closeModalName"></strong></p>
                    <label for="closeReason">سبب الإغلاق <span class="rec-dialog__required" aria-hidden="true">*</span></label>
                    <select id="closeReason" class="rec-dialog__input mb-3" required>
                        <option value="">اختر السبب</option>
                        @foreach (\App\Models\Record::CLOSURE_REASONS as $value => $label)
                            <option value="{{ $value }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <label for="closeNotes">ملاحظة <span class="rec-dialog__required d-none" id="closeNotesRequired" aria-hidden="true">*</span></label>
                    <textarea id="closeNotes" class="rec-dialog__input" rows="3" maxlength="2000"></textarea>
                    <p class="rec-dialog__error d-none" id="closeError" role="alert"></p>
                </div>
                <div class="rec-form__foot">
                    <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                    <button type="submit" class="rec-btn rec-btn--primary" id="closeSubmit">إغلاق الحالة</button>
                </div>
            </form>
        </div>
    </div>
</div>
