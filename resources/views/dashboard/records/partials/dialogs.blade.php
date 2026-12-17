{{-- نافذة الطباعة ونموذج تصدير الإكسيل --}}
<div class="modal fade" id="printReport" tabindex="-1" role="dialog" aria-labelledby="printReportTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="printReportTitle">طباعة تقرير</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <form action="{{route('records.print')}}" method="post" target="_blank">
                <div class="modal-body">
                    @csrf
                    <div class="form-group col-md-12">
                        <label for="report">نوع التقرير</label>
                        <select name="report" id="report" class="form-control" required>
                            <option value="" disabled selected>اختر</option>
                            <option value="basic">أساسي</option>
                            @can('financial','App\\Models\Record')
                                <option value="mali">مالي</option>
                            @endcan
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="submit" class="btn btn-info">طباعة</button>
                </div>
            </form>
        </div>
    </div>
</div>

<form action="{{route('records.export')}}" id="exportExcelForm" style="display: none;" method="post" target="_blank">
    <div class="modal-body">
        @csrf
    </div>
    <div class="modal-footer">
        <button type="submit" class="btn btn-info">طباعة</button>
    </div>
</form>

{{-- سبب رفض الإدارة: يُطلب عند اختيار «مرفوض» من الجدول --}}
<div class="modal fade rec-dialog" id="rejectModal" tabindex="-1" role="dialog" aria-labelledby="rejectModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <form id="rejectForm" novalidate>
                <div class="rec-form__head">
                    <h5 class="rec-form__title" id="rejectModalTitle">رفض الحالة</h5>
                    <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
                </div>
                <div class="rec-dialog__body">
                    <p class="rec-dialog__text">المريض: <strong id="rejectModalName"></strong></p>
                    <label for="rejectReason">سبب الرفض <span class="rec-dialog__required" aria-hidden="true">*</span></label>
                    <textarea id="rejectReason" class="rec-dialog__input" rows="3" maxlength="2000" required></textarea>
                    <p class="rec-dialog__error d-none" id="rejectError" role="alert">سبب الرفض مطلوب</p>
                </div>
                <div class="rec-form__foot">
                    <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                    <button type="submit" class="rec-btn rec-btn--primary">تأكيد الرفض</button>
                </div>
            </form>
        </div>
    </div>
</div>

{{-- عرض سبب الرفض (صفحة «تم الرفض») --}}
<div class="modal fade rec-dialog" id="reasonModal" tabindex="-1" role="dialog" aria-labelledby="reasonModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="rec-form__head">
                <h5 class="rec-form__title" id="reasonModalTitle">سبب الرفض</h5>
                <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
            </div>
            <div class="rec-dialog__body">
                <dl class="rec-dialog__facts">
                    <dt>المريض</dt><dd id="reasonModalName"></dd>
                    <dt>جهة الرفض</dt><dd id="reasonModalBy"></dd>
                </dl>
                <p class="rec-dialog__reason" id="reasonModalText"></p>
            </div>
            <div class="rec-form__foot">
                <button type="button" class="rec-btn" data-dismiss="modal">إغلاق</button>
            </div>
        </div>
    </div>
</div>

@if (! auth()->user()->isBranchUser() && auth()->user()->can('archived', \App\Models\Record::class))
    @include('dashboard.records.partials.close-modal')
@endif
