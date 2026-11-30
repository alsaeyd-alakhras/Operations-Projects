{{-- الفرع ورد المكتب وقرار الإدارة (جزء من editModal؛ يستخدم $locked و$isBranchUser) --}}
<section class="rec-section {{ $isBranchUser ? 'rec-decision' : '' }}">
    <h6 class="rec-section__title">{{ $isBranchUser ? 'رد المكتب' : 'الفرع والمتابعة' }}</h6>
    <div class="row">
        @if (! $isBranchUser)
        <div class="form-group col-md-3">
            <label for="branch_id">الفرع</label>
            <select name="branch_id" id="branch_id" class="form-control form-control-alternative" {{ $locked('branch_name') ? 'disabled' : '' }}>
                <option value="">اختر الفرع</option>
                @foreach (\App\Models\Branch::orderBy('name')->get() as $branch)
                    <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                @endforeach
            </select>
            <small class="rec-field-hint" id="branchHint" style="display: none;"></small>
        </div>
        @endif
        {{-- رد المكتب وقرار الإدارة ليسا من حقول الإدخال: لا يظهران عند الإضافة --}}
        <div class="form-group col-md-3 rec-decision">
            <label for="eligible">يستحق</label>
            <select name="eligible" id="eligible" class="form-control form-control-alternative" {{ $isBranchUser ? '' : 'disabled' }}>
                <option value="">لم يُحدد</option>
                <option value="1">يستحق</option>
                <option value="0">لا يستحق</option>
            </select>
            <small class="rec-field-hint" id="replyHint" style="display: none;"></small>
        </div>
        <div class="form-group col-md-6 rec-decision">
            <label for="branch_notes">ملاحظات الفرع</label>
            <textarea name="branch_notes" id="branch_notes" rows="2" maxlength="2000" class="form-control form-control-alternative" {{ $isBranchUser ? '' : 'disabled' }}></textarea>
        </div>
        @can('management','App\\Models\Record')
        <div class="form-group col-md-3 rec-decision">
            <label for="management_status">حالة موافقة الإدارة</label>
            <select name="management_status" id="management_status" class="form-control form-control-alternative">
                <option value="">لم يحدد</option>
                @foreach (App\Models\Record::MANAGEMENT_STATUSES as $key => $label)
                    <option value="{{ $key }}">{{ $label }}</option>
                @endforeach
            </select>
            <small class="rec-field-hint" id="decisionHint" style="display: none;"></small>
        </div>
        <div class="form-group col-md-9 rec-decision">
            <label for="management_notes">ملاحظات الإدارة</label>
            <textarea name="management_notes" id="management_notes" rows="2" maxlength="2000" class="form-control form-control-alternative"></textarea>
        </div>
        @endcan
    </div>
</section>
