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
    $selectedType = $linked ? \App\Models\Financier::TYPE_ASSOCIATION : old('type', $financier->type);
    // رقم ممول الجمعية يُعرض برقم الموازنة وسنته، والمخزّن لا يتغير
    $number = \App\Models\Financier::numberParts($financier->exists ? $financier->financier_number : null);
@endphp
<div class="rec-form rec-form--page">
    <div class="rec-form__body">
        <section class="rec-section" id="fin-allocation" data-url="{{ route('financiers.allocations', $financier->exists ? ['except' => $financier->id] : []) }}" data-exists="{{ $financier->exists ? 1 : 0 }}" data-linked="{{ $linked ? 1 : 0 }}" data-old="{{ old('allocation') }}" data-current="{{ $linked ? $financier->allocation_year.'-'.$financier->allocation_number : '' }}">
            <h6 class="rec-section__title">نوع الممول</h6>
            @if ($linked)
                <input type="hidden" name="type" value="{{ \App\Models\Financier::TYPE_ASSOCIATION }}">
                <p class="fin-note">
                    <span class="rec-chip">{{ $financier->type_label }}</span>
                    مربوط بتخصيص رقم الموازنة {{ $financier->allocation_number }} لسنة {{ $financier->allocation_year }}. يمكنك تعديل الاسم والمبلغ، أما رقم الموازنة فلا يتغير.
                </p>
                <label class="rec-check" for="to_external"><input type="checkbox" id="to_external" name="to_external" value="1"> <span>تحويل إلى ممول خارجي (يُفصل عن التخصيص)</span></label>
                <button type="button" class="fin-suggest" id="fin-allocation-refresh">تحديث الاسم والمبلغ من برنامج التخصيصات</button>
            @else
                <div class="fin-types">
                    @foreach (\App\Models\Financier::TYPES as $typeKey => $typeLabel)
                        <label class="rec-check fin-type" for="type_{{ $typeKey }}">
                            <input type="radio" id="type_{{ $typeKey }}" name="type" value="{{ $typeKey }}" @checked($selectedType === $typeKey)>
                            <span>
                                <strong>{{ $typeLabel }}</strong>
                                <small>{{ $typeKey === \App\Models\Financier::TYPE_ASSOCIATION ? 'من برنامج التخصيصات، ويتعبى اسمه ومبلغه منه' : 'تُدخل بياناته بنفسك' }}</small>
                            </span>
                        </label>
                    @endforeach
                </div>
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
                <div class="form-group col-md-4">
                    <x-form.input label="الاسم" :value="$financier->name" name="name" placeholder="اسم الممول" required autofocus />
                </div>
                <div class="form-group col-md-4" id="fin-number-group" data-suggest-external="{{ \App\Models\Financier::suggestedNumber() }}" data-suggest-association="{{ \App\Models\Financier::suggestedAssociationNumber() }}">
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
                <div class="form-group col-md-4" id="fin-alloc-number" @if (! $linked) hidden @endif>
                    <label for="fin-alloc-number-value">رقم التخصيص (رقم الموازنة)</label>
                    <input type="text" class="form-control" id="fin-alloc-number-value" readonly placeholder="من التخصيص المختار" value="{{ $linked ? $financier->allocation_number : '' }}">
                    <p class="fin-note" id="fin-alloc-number-year">{{ $linked && $financier->allocation_year ? 'سنة التخصيص '.$financier->allocation_year : '' }}</p>
                </div>
                <div class="form-group col-md-4">
                    <x-form.input :value="$financier->stage" name="stage" label="المرحلة (اختياري)" placeholder="" />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input :value="$financier->maneger_name" name="maneger_name" label="المدير" placeholder="" />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input type="number" step="0.01" min="0" :value="$financier->amount_ils" name="amount_ils" label="المبلغ ش" placeholder="" required />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input type="number" min="0" :value="$financier->number_cases" name="number_cases" label="عدد الحالات (اختياري)" placeholder="" />
                </div>
            </div>
        </section>
        <section class="rec-section">
            <h6 class="rec-section__title">مرفق التخصيص (اختياري)</h6>
            @if ($financier->hasAttachment())
                <p class="fin-note"><i class="fe fe-paperclip"></i> <a href="{{ route('financiers.attachment', $financier->id) }}" target="_blank" rel="noopener">{{ $financier->attachment_name }}</a> (رفع ملف جديد يستبدله)</p>
            @endif
            <input type="file" name="attachment" id="attachment" class="form-control-file" accept=".{{ implode(',.', \App\Support\UploadedDocument::EXTENSIONS) }}">
            <p class="fin-note">PDF أو صورة أو مستند Word، حتى {{ floor(\App\Support\UploadedDocument::uploadLimit() / 1048576) }} ميجابايت.</p>
            @error('attachment')
                <p class="fin-note fin-note--danger">{{ $message }}</p>
            @enderror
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
            @if ($financier->hasReceipt())
                <p class="fin-note"><i class="fe fe-paperclip"></i> <a href="{{ route('financiers.receipt', $financier->id) }}" target="_blank" rel="noopener">{{ $financier->receipt_name }}</a>
                    — رفعه {{ $financier->receiptUploaderName() ?? 'غير معروف' }} {{ $financier->receipt_uploaded_at?->format('Y-m-d H:i') }} (رفع ملف جديد يستبدله)</p>
            @endif
            <input type="file" name="receipt" id="receipt" class="form-control-file" accept=".{{ implode(',.', \App\Support\UploadedDocument::EXTENSIONS) }}">
            <p class="fin-note">PDF أو صورة أو مستند Word، حتى {{ floor(\App\Support\UploadedDocument::uploadLimit() / 1048576) }} ميجابايت.</p>
            @error('receipt')
                <p class="fin-note fin-note--danger">{{ $message }}</p>
            @enderror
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
