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
                    <input type="hidden" name="data" value="">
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
        <input type="hidden" name="data" value="">
    </div>
    <div class="modal-footer">
        <button type="submit" class="btn btn-info">طباعة</button>
    </div>
</form>
