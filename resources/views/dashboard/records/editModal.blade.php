@php
    // الحقل مقفل ليوزر الفرع، أو لعمود خارج ملف الأعمدة المقيّد؛ الحقل المقفل لا يُرسل عند الحفظ (والسيرفر يتجاهله)
    // العلامة الإجبارية ورسائل الأخطاء يضيفها public/js/records/form.js بحسب السجل (جديد أو قديم)
    $isBranchUser = auth()->user()->isBranchUser();
    $allowedColumns = auth()->user()->allowedRecordColumns();
    $locked = fn (string $column) => $isBranchUser || ($allowedColumns !== null && ! in_array($column, $allowedColumns, true));
@endphp
<div class="rec-form__head">
    <h5 class="rec-form__title" id="recordFormTitle">السجل</h5>
    <button type="button" class="rec-form__x" data-dismiss="modal" aria-label="إغلاق"><i class="fe fe-x"></i></button>
</div>
<div class="rec-form__body">
    <div class="alert alert-danger" role="alert" id="alerts" style="display: none;"></div>

    {{-- المكتب يقرر من النموذج: قسمه أولاً --}}
    @if ($isBranchUser)
        @include('dashboard.records.partials.form-decision')
    @endif

    <section class="rec-section">
        <h6 class="rec-section__title">بيانات المريض</h6>
        <div class="row">
            <div class="form-group col-md-6">
                <x-form.input name="name" label="اسم المريض" list="names_list" maxlength="255" autocomplete="off" :disabled="$locked('name')" />
                <datalist id="names_list">
                    @foreach ($names as $name)
                        <option value="{{$name}}">
                    @endforeach
                </datalist>
            </div>
            <div class="form-group col-md-3">
                <x-form.input name="patient_ID" maxlength="9" inputmode="numeric" autocomplete="off" label="رقم الهوية" :disabled="$locked('patient_ID')" />
            </div>
            <div class="form-group col-md-3">
                {{-- نصي: بعض الأعمار القديمة ليست أرقاماً (مثل 6m) وحقل الرقم يفرغها --}}
                <x-form.input name="age" inputmode="decimal" autocomplete="off" label="عمر المريض" :disabled="$locked('age')" />
            </div>
            <div class="col-12 rec-dup-hint" id="duplicateHint" role="status" style="display: none;"></div>
            <div class="form-group col-md-3">
                <x-form.input name="phone_number1" maxlength="10" inputmode="tel" autocomplete="off" label="جوال 1" :disabled="$locked('phone_number1')" />
            </div>
            <div class="form-group col-md-3">
                <x-form.input name="phone_number2" maxlength="10" inputmode="tel" autocomplete="off" label="جوال 2" :disabled="$locked('phone_number2')" />
            </div>
            <div class="form-group col-md-6">
                <x-form.input name="address" label="العنوان الحالي" maxlength="255" :disabled="$locked('address')" />
            </div>
            <div class="form-group col-md-6">
                <x-form.input name="displacement_address" label="العنوان السابق (غير النازح يكتب عنوانه نفسه)" maxlength="255" :disabled="$locked('displacement_address')" />
            </div>
        </div>
    </section>

    <section class="rec-section">
        <h6 class="rec-section__title">الحالة الاجتماعية</h6>
        <div class="row">
            <div class="form-group col-md-6">
                <label for="displacement_status">حالة النزوح والسكن وتضرر البيت</label>
                <select name="displacement_status" id="displacement_status" class="form-control form-control-alternative" {{ $locked('displacement_status') ? 'disabled' : '' }}>
                    <option value=""></option>
                    @foreach (\App\Models\Record::DISPLACEMENT_STATUSES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-6">
                <label for="income_status">مصادر الدخل والوضع المالي</label>
                <select name="income_status" id="income_status" class="form-control form-control-alternative" {{ $locked('income_status') ? 'disabled' : '' }}>
                    <option value=""></option>
                    @foreach (\App\Models\Record::INCOME_STATUSES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-6">
                <label for="family_burden">حجم الأسرة والحالات الخاصة</label>
                <select name="family_burden" id="family_burden" class="form-control form-control-alternative" {{ $locked('family_burden') ? 'disabled' : '' }}>
                    <option value=""></option>
                    @foreach (\App\Models\Record::FAMILY_BURDENS as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group col-md-6">
                <label for="distributed">تم التوزيع</label>
                <select name="distributed" id="distributed" class="form-control form-control-alternative" {{ $locked('distributed') ? 'disabled' : '' }}>
                    <option value=""></option>
                    <option value="1">نعم</option>
                    <option value="0">لا</option>
                </select>
            </div>
        </div>
    </section>

    <section class="rec-section">
        <h6 class="rec-section__title">العملية</h6>
        <div class="row">
            <div class="form-group col-md-3">
                @can('date','App\\Models\Record')
                    <x-form.input type="date" name="date" label="التاريخ" :disabled="$locked('date')" />
                @else
                    <x-form.input type="date" name="date" label="التاريخ" readonly :disabled="$locked('date')" />
                @endcan
            </div>
            <div class="form-group col-md-3">
                <x-form.input name="operation" list="operations_list" label="العملية" maxlength="255" autocomplete="off" :disabled="$locked('operation')" />
                <datalist id="operations_list">
                    @foreach ($operations as $operation)
                        <option value="{{$operation}}">
                    @endforeach
                </datalist>
            </div>
            <div class="form-group col-md-3">
                <label for="doctor">اسم الطبيب</label>
                {{-- الخيارات تُحمّل من قائمة الأطباء (select2 ويقبل اسماً جديداً) --}}
                <select name="doctor" id="doctor" class="form-control form-control-alternative" {{ $locked('doctor') ? 'disabled' : '' }}>
                    <option value=""></option>
                </select>
            </div>
            <div class="form-group col-md-3">
                <x-form.input name="anesthesia" list="anesthesias_list" label="طبيب التخدير" maxlength="255" autocomplete="off" :disabled="$locked('anesthesia')" />
                <datalist id="anesthesias_list">
                    @foreach ($anesthesias as $anesthesia)
                        <option value="{{$anesthesia}}">
                    @endforeach
                </datalist>
            </div>
        </div>
    </section>

    <section class="rec-section">
        <h6 class="rec-section__title">المالية</h6>
        <div class="row">
            <div class="form-group col-md-3">
                <x-form.input type="number" min="0" name="amount" label="التكلفة (المبلغ المطلوب)" :disabled="$locked('amount')" />
            </div>
            @can('financial','App\\Models\Record')
            <div class="form-group col-md-3">
                <x-form.input type="number" min="0" name="doctor_share" label="حصة الطبيب" :disabled="$locked('doctor_share')" />
            </div>
            <div class="form-group col-md-3">
                <x-form.input type="number" min="0" name="anesthesiologists_share" label="حصة طبيب التخدير" value="0" :disabled="$locked('anesthesiologists_share')" />
            </div>
            <div class="form-group col-md-3">
                <x-form.input type="number" min="0" name="bed" label="المبيت" value="0" :disabled="$locked('bed')" />
            </div>
            @if (\App\Models\Record::showsPrivate())
            <div class="form-group col-md-3">
                <x-form.input type="number" min="0" name="private" label="خاص" :disabled="$locked('private')" />
            </div>
            @endif
            @endcan
        </div>
    </section>

    <section class="rec-section">
        <h6 class="rec-section__title">ملاحظات وحالة</h6>
        <div class="row">
            <div class="form-group col-md-6">
                <x-form.input type="text" name="notes" label="ملاحظات" :disabled="$locked('notes')" />
            </div>
            <div class="form-group col-md-6">
                <x-form.input type="text" name="notes_2" label="ملاحظات ثانوية" :disabled="$locked('notes_2')" />
            </div>
            {{-- لا تظهر عند الإضافة، وتحتاج صلاحية «تمت العملية» --}}
            <div class="form-group col-md-3 editForm">
                <label class="rec-check" for="done"><input type="checkbox" name="done" id="done" {{ $locked('done') || ! auth()->user()->can('done', \App\Models\Record::class) ? 'disabled' : '' }}> تمت العملية</label>
                <small class="rec-field-hint" id="doneHint" style="display: none;"></small>
            </div>
            <div class="form-group col-md-3 editForm">
                <x-form.input name="user_name" label="اسم المستخدم"  disabled />
            </div>
            @include('dashboard.records.partials.consent-form')
        </div>
    </section>

    @if (! $isBranchUser)
        @include('dashboard.records.partials.form-decision')
    @endif

    {{-- آخر النموذج: جهة الترشيح، والمؤسسة هي الممول --}}
    <section class="rec-section">
        <h6 class="rec-section__title">جهة الترشيح</h6>
        <p class="rec-note" id="legacyNote" style="display: none;">سجل قديم: يُحفظ دون استكمال النواقص. إذا اخترت له جهة ترشيح صار كالسجل الجديد (كل الحقول الإجبارية، وموافقة الإدارة قبل «تمت»).</p>
        <div class="row">
            <div class="form-group col-md-4">
                <label for="nomination_source">جهة الترشيح</label>
                <select name="nomination_source" id="nomination_source" class="form-control form-control-alternative" {{ $locked('nomination_source') ? 'disabled' : '' }}>
                    <option value="">غير محددة (سجل قديم)</option>
                    @foreach (\App\Models\Record::NOMINATION_SOURCES as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </select>
            </div>
            @if (! $locked('financier_number'))
            <div class="form-group col-md-5" id="organisationBox" style="display: none;">
                <label for="org_picker">المؤسسة</label>
                <select id="org_picker" class="form-control form-control-alternative">
                    <option value=""></option>
                </select>
                @if (! $locked('financier'))
                    <button type="button" class="rec-link" id="orgNewButton"><i class="fe fe-plus"></i> مؤسسة جديدة</button>
                @endif
            </div>
            @endif
            <div class="form-group col-md-3">
                <x-form.input name="financier_number" inputmode="numeric" autocomplete="off" list="financier_numbers_list" label="رقم الممول" :disabled="$locked('financier_number')" />
                <datalist id="financier_numbers_list">
                    @foreach ($financiers as $financier)
                        <option value="{{$financier}}">
                    @endforeach
                </datalist>
            </div>
            @if (! $locked('financier_number') && ! $locked('financier'))
            <div class="col-12" id="orgAdd" style="display: none;">
                <div class="rec-org-add">
                    <div class="row">
                        <div class="form-group col-md-8">
                            <label for="org_new_name">اسم المؤسسة الجديدة</label>
                            <input type="text" id="org_new_name" class="form-control" maxlength="255" autocomplete="off">
                        </div>
                        <div class="form-group col-md-4">
                            <label for="org_new_number">رقم الممول (مقترح ويمكن تعديله)</label>
                            <input type="text" id="org_new_number" class="form-control" inputmode="numeric" maxlength="12" autocomplete="off">
                        </div>
                    </div>
                    <p class="rec-org-add__message" id="orgAddMessage" role="alert" style="display: none;"></p>
                    <div class="rec-org-add__actions">
                        <button type="button" class="rec-btn rec-btn--primary" id="orgAddSave">إضافة المؤسسة</button>
                        <button type="button" class="rec-btn" id="orgAddCancel">إلغاء الإضافة</button>
                        <small class="rec-field-hint">تُستكمل بقية بياناتها لاحقاً من صفحة الممولين.</small>
                    </div>
                </div>
            </div>
            @endif
        </div>
    </section>
</div>

<div class="rec-form__foot" id="btns_form">
    @include('dashboard.records.partials.import-form-button')
    <button type="button" class="rec-btn" data-dismiss="modal"><i class="fe fe-x"></i> إلغاء</button>
    <button type="button" id="update" class="btn rec-btn rec-btn--primary"><i class="fe fe-check"></i> حفظ التعديلات</button>
</div>

{{-- تأكيد الحفظ عند وجود سجل سابق بنفس رقم الهوية (تنبيه لا منع) --}}
<div class="rec-confirm" id="duplicateConfirm" role="alertdialog" aria-modal="true" aria-labelledby="duplicateTitle" style="display: none;">
    <div class="rec-confirm__card">
        <h6 class="rec-confirm__title" id="duplicateTitle"><i class="fe fe-alert-triangle"></i> <span></span></h6>
        <div class="rec-confirm__body" id="duplicateList"></div>
        <div class="rec-confirm__actions">
            <button type="button" class="rec-btn" id="duplicateBack">رجوع للتعديل</button>
            <button type="button" class="rec-btn rec-btn--primary" id="duplicateSave">تأكيد وحفظ</button>
        </div>
    </div>
</div>
