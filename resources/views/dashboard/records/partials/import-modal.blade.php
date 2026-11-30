{{-- نافذة الاستيراد الحالية (إلى أن تحل محلها صفحة records/import). $page = index | archived --}}
@if ($page === 'index')
    @can('import','App\\Models\Record')
    @if (!auth()->user()->isBranchUser())
    <div class="modal fade" id="importExcel" tabindex="-1" role="dialog" aria-labelledby="importExcelTitle" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <h5 class="modal-title" id="importExcelTitle">استيراد من ملف Excel</h5>
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close">
                        <span aria-hidden="true">&times;</span>
                    </button>
                </div>
                <form action="{{route('records.import')}}" method="post" enctype="multipart/form-data">
                    @csrf
                    <div class="modal-body">
                        <div class="form-group col-md-12">
                            <label for="report">إختيار الملف</label>
                            <input type="file" name="file" id="file" class="form-control" required>
                        </div>
                        <span>تحميل نموذج الإستيراد
                            @can('financial','App\\Models\Record')
                            <a href="{{asset('files/records_template.xlsx')}}" class="nav-link d-inline" download="نموذج الإستيراد">من هنا</a>
                            @else
                            <a href="{{asset('files/records_template2.xlsx')}}" class="nav-link d-inline" download="نموذج الإستيراد">من هنا</a>
                            @endcan
                        </span>
                    </div>
                    <div class="modal-footer">
                        <button type="submit" class="btn btn-info">استيراد</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
    @endif
    @endcan
@endif
