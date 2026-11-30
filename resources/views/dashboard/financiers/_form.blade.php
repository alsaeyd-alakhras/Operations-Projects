{{-- $financier، $orphanNumbers، $linkedCount (حالات رقمه: إن وجدت لا يتغير الرقم) --}}
@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/financiers.css') }}">
    <script>
        try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
    </script>
@endpush
@php($numberLocked = $financier->exists && $linkedCount > 0)
<div class="rec-form rec-form--page">
    <div class="rec-form__body">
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
                <div class="form-group col-md-4">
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
                        <div id="fin-number-check" data-url="{{ route('financiers.checkNumber') }}" data-except="{{ $financier->id }}" data-original="{{ $financier->financier_number && $financier->exists ? $financier->financier_number : '' }}">
                            <p class="fin-note fin-note--warn" role="alert" hidden></p>
                            <button type="button" class="fin-suggest" hidden></button>
                        </div>
                    @endif
                </div>
                <div class="form-group col-md-4">
                    <x-form.input :value="$financier->stage" name="stage" label="المرحلة" placeholder="" required />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input :value="$financier->maneger_name" name="maneger_name" label="المدير" placeholder="" />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input type="number" step="0.01" min="0" :value="$financier->amount_ils" name="amount_ils" label="المبلغ ش" placeholder="" required />
                </div>
                <div class="form-group col-md-4">
                    <x-form.input type="number" min="0" :value="$financier->number_cases" name="number_cases" label="عدد الحالات" placeholder="" required />
                </div>
            </div>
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
