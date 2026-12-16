{{--
    تغيير ممول الحالة من الجدول (public/js/records/financier.js). يظهر لمن يحق له records.update
    وتحديد رقم الممول؛ الخادم يفحص ذلك من جديد في records.update و records.organisations.*.
--}}
@php
    $pickerUser = auth()->user();
    $pickerColumns = $pickerUser->allowedRecordColumns();
    $pickerAllows = fn (string $column) => $pickerColumns === null || in_array($column, $pickerColumns, true);
    $mayPick = ! $pickerUser->isBranchUser() && $pickerAllows('financier_number')
        && $pickerUser->can('update', \App\Models\Record::class)
        && $pickerUser->can('financierNumber', \App\Models\Record::class);
@endphp
@if ($mayPick)
    @if ($pickerAllows('financier'))
        <div class="modal fade rec-dialog" id="finAddModal" tabindex="-1" role="dialog" aria-labelledby="finAddTitle" aria-hidden="true">
            <div class="modal-dialog modal-dialog-centered" role="document">
                <div class="modal-content">
                    <form id="finAddForm" novalidate>
                        <div class="modal-header">
                            <h5 class="modal-title" id="finAddTitle">إضافة ممول جديد</h5>
                            <button type="button" class="close ml-0 mr-auto" data-dismiss="modal" aria-label="إغلاق"><span aria-hidden="true">&times;</span></button>
                        </div>
                        <div class="modal-body">
                            <p class="rec-field-hint">سيُحدد للحالة: <b id="finAddCase"></b></p>
                            <div class="form-group">
                                <label for="finAddName">اسم الممول / المؤسسة</label>
                                <input type="text" id="finAddName" class="form-control" maxlength="255" autocomplete="off">
                            </div>
                            <div class="form-group">
                                <label for="finAddNumber">رقم الممول (مقترح ويمكن تعديله)</label>
                                <input type="text" id="finAddNumber" class="form-control" inputmode="numeric" maxlength="12" autocomplete="off">
                            </div>
                            <p class="rec-org-add__message" id="finAddMessage" role="alert" hidden></p>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="rec-btn" data-dismiss="modal">إلغاء</button>
                            <button type="submit" class="rec-btn rec-btn--primary" id="finAddSave">إضافة وتحديد</button>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    @endif
    @push('scripts')
        <script>RecordsPage.config.financier = @json(['canAdd' => $pickerAllows('financier')]);</script>
        <script src="{{ \App\Support\PublicAsset::url('js/records/financier.js') }}"></script>
    @endpush
@endif
