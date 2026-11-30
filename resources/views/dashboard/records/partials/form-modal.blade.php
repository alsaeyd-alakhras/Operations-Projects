{{-- نافذة إضافة/تعديل السجل --}}
<div class="modal fade" id="editRecord" tabindex="-1" role="dialog" aria-labelledby="recordFormTitle" aria-hidden="true" data-backdrop="static" data-keyboard="false">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <form id="editForm" class="rec-form" enctype="multipart/form-data">
                @include('dashboard.records.editModal')
            </form>
        </div>
    </div>
</div>
