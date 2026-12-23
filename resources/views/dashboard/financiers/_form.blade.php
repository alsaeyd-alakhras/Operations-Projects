{{-- $financier، $orphanNumbers، $linkedCount (حالات رقمه: إن وجدت لا يتغير الرقم) --}}
@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/financiers.css') }}">
    <script>
        try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
    </script>
@endpush
@php
    $linked = $financier->exists && $financier->isAssociation();
    $numberLocked = false;
    $selectedType = old('type', $financier->type ?: \App\Models\Financier::TYPE_EXTERNAL);
    // رقم ممول الجمعية يُعرض برقم الموازنة وسنته، والمخزّن لا يتغير
    $number = \App\Models\Financier::numberParts($financier->exists ? $financier->financier_number : null);
@endphp
<div class="rec-form rec-form--page">
    <div class="rec-form__body">
        <section class="rec-section" id="fin-allocation" data-url="{{ route('financiers.allocations', $financier->exists ? ['except' => $financier->id] : []) }}" data-exists="{{ $financier->exists ? 1 : 0 }}" data-linked="{{ $linked ? 1 : 0 }}" data-old="{{ old('allocation') }}" data-current="{{ $linked ? $financier->allocation_year.'-'.$financier->allocation_number : '' }}">
            <h6 class="rec-section__title">نوع الممول <small>بدّل بينهما بنقرة، ويتغير النموذج فوراً</small></h6>
            <div class="fin-types">
                @foreach (\App\Models\Financier::TYPES as $typeKey => $typeLabel)
                    <label class="rec-check fin-type" for="type_{{ $typeKey }}">
                        <input type="radio" id="type_{{ $typeKey }}" name="type" value="{{ $typeKey }}" @checked($selectedType === $typeKey)>
                        <span>
                            <strong>{{ $typeLabel }}</strong>
                            <small>{{ $typeKey === \App\Models\Financier::TYPE_ASSOCIATION ? 'مربوط بتخصيص من برنامج التخصيصات، ويتعبى اسمه ومبلغه منه' : 'تُدخل بياناته بنفسك، بلا رقم تخصيص' }}</small>
                        </span>
                    </label>
                @endforeach
            </div>
            @if ($linked)
                <div class="fin-linked" id="fin-linked-info">
                    <span><i class="fe fe-link"></i> التخصيص الحالي: <strong dir="ltr">{{ $financier->allocation_number }} · {{ $financier->allocation_year }}</strong> (لا يتغير)</span>
                    <button type="button" class="fin-suggest" id="fin-allocation-refresh">تحديث الاسم والمبلغ من برنامج التخصيصات</button>
                </div>
                <p class="fin-note fin-note--warn" id="fin-detach-note" hidden>عند الحفظ يُفصل الممول عن التخصيص ويصير خارجياً، ويبقى رقمه وحالاته كما هي.</p>
            @endif
            <div id="fin-allocation-box" hidden>
                <div class="row">
                    <div class="form-group col-lg-8 mb-0">
                        <label for="allocation">اختر التخصيص (قسم الصحة)</label>
                        <select name="allocation" id="allocation" class="form-control" disabled>
                            <option value=""></option>
                        </select>
                    </div>
                </div>
                <p class="fin-note" id="fin-allocation-state" role="status"></p>
            </div>
            @error('allocation')
                <p class="fin-note fin-note--danger">{{ $message }}</p>
            @enderror
        </section>
        <section class="rec-section">
            <h6 class="rec-section__title">
                بيانات الممول
                @if ($financier->exists && $financier->isIncomplete())
                    <span class="rec-chip rec-chip--amber">بيانات ناقصة</span>
                @endif
            </h6>
            <div class="row">
                <div class="form-group col-md-6">
                    <x-form.input label="الاسم" :value="$financier->name" name="name" placeholder="اسم الممول" required autofocus />
                </div>
                <div class="form-group col-md-3" id="fin-number-group" data-suggest-external="{{ \App\Models\Financier::suggestedNumber() }}" data-suggest-association="{{ \App\Models\Financier::suggestedAssociationNumber() }}">
                    @if ($numberLocked)
                        <label for="financier_number">رقم الممول</label>
                        <input type="text" class="form-control @error('financier_number') is-invalid @enderror" id="financier_number" name="financier_number" value="{{ $financier->financier_number }}" readonly required>
                        @error('financier_number')
                            <div class="invalid-feedback">{{ $message }}</div>
                        @enderror
                        <p class="fin-note"><i class="fe fe-lock"></i> مرتبط بسجلات (عددها {{ number_format($linkedCount) }})، فلا يمكن تغيير رقمه.</p>
                    @else
                        <x-form.input type="number" min="1" list="financier_numbers_list" :value="$financier->financier_number" name="financier_number" label="رقم الممول" required />
                        <datalist id="financier_numbers_list">
                            @foreach ($orphanNumbers as $orphanNumber)
                                <option value="{{ $orphanNumber }}">
                            @endforeach
                        </datalist>
                        @if ($financier->exists && $linkedCount > 0)
                            <p class="fin-note"><i class="fe fe-repeat"></i> عند تغيير الرقم يتغير في كل حالاته (عددها {{ number_format($linkedCount) }}).</p>
                        @endif
                        <div id="fin-number-check" data-url="{{ route('financiers.checkNumber') }}" data-except="{{ $financier->id }}" data-original="{{ $financier->financier_number && $financier->exists ? $financier->financier_number : '' }}">
                            <p class="fin-note fin-note--warn" role="alert" hidden></p>
                            <button type="button" class="fin-suggest" hidden></button>
                        </div>
                    @endif
                </div>
                <div class="form-group col-md-3" id="fin-alloc-number" @if (! $linked) hidden @endif>
                    <label for="fin-alloc-number-value">رقم التخصيص (رقم الموازنة)</label>
                    <input type="text" class="form-control" id="fin-alloc-number-value" readonly placeholder="من التخصيص المختار" value="{{ $linked ? $financier->allocation_number : '' }}">
                    <p class="fin-note" id="fin-alloc-number-year">{{ $linked && $financier->allocation_year ? 'سنة التخصيص '.$financier->allocation_year : '' }}</p>
                </div>
                <div class="form-group col-md-3">
                    <x-form.input :value="$financier->stage" name="stage" label="المرحلة (اختياري)" placeholder="" />
                </div>
                <div class="form-group col-md-3">
                    <x-form.input :value="$financier->maneger_name" name="maneger_name" label="المدير" placeholder="" />
                </div>
                <div class="form-group col-md-3">
                    <x-form.input type="number" step="0.01" min="0" :value="$financier->amount_ils" name="amount_ils" label="المبلغ ش" placeholder="" required />
                </div>
                <div class="form-group col-md-3">
                    <x-form.input type="number" min="0" :value="$financier->number_cases" name="number_cases" label="عدد الحالات (اختياري)" placeholder="" />
                </div>
            </div>
        </section>
        <section class="rec-section">
            <h6 class="rec-section__title">مرفق التخصيص <small>(اختياري)</small></h6>
            @include('dashboard.financiers._file', [
                'name' => 'attachment', 'id' => 'attachment',
                'current' => $financier->hasAttachment() ? ['url' => route('financiers.attachment', $financier->id), 'name' => $financier->attachment_name] : null,
            ])
        </section>
        <section class="rec-section">
            <h6 class="rec-section__title">حالة المشروع</h6>
            <div class="rec-check-grid">
                @foreach (\App\Models\Financier::FLAGS as $flag => $flagLabel)
                    <label class="rec-check" for="{{ $flag }}">
                        <input type="checkbox" id="{{ $flag }}" name="{{ $flag }}" @checked($errors->any() ? old($flag) !== null : $financier->{$flag} == 1)> {{ $flagLabel }}
                    </label>
                @endforeach
            </div>
        </section>
        <section class="rec-section" id="receiptSection">
            <h6 class="rec-section__title">سند القبض <small>(إلزامي عند تحديد «دفع المشروع (قبض المال)»)</small></h6>
            @include('dashboard.financiers._file', [
                'name' => 'receipt', 'id' => 'receipt',
                'current' => $financier->hasReceipt() ? ['url' => route('financiers.receipt', $financier->id), 'name' => $financier->receipt_name, 'meta' => 'رفعه '.($financier->receiptUploaderName() ?? 'غير معروف').' '.$financier->receipt_uploaded_at?->format('Y-m-d H:i')] : null,
            ])
        </section>
    </div>
    <div class="rec-form__foot">
        <a href="{{ route('financiers.index', $financier->archive ? ['archive' => 1] : []) }}" class="rec-btn"><i class="fe fe-x"></i> إلغاء</a>
        <button type="submit" class="rec-btn rec-btn--primary">
            <i class="fe fe-check"></i> {{ $btn_label ?? ($financier->exists ? 'حفظ التعديلات' : 'أضف') }}
        </button>
    </div>
</div>
@push('scripts')
    <script src="{{ \App\Support\PublicAsset::url('js/financiers/form.js') }}"></script>
@endpush
