@push('styles')
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
    <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/doctors.css') }}">
    <script>
        try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
    </script>
@endpush
<div class="rec-form rec-form--page">
    <div class="rec-form__body">
        <section class="rec-section">
            <h6 class="rec-section__title">بيانات الطبيب <small>يُحفظ الاسم بدون «د» أو «دكتور»</small></h6>
            <div class="row">
                <div class="form-group col-md-6">
                    <x-form.input label="اسم الطبيب" :value="$doctor->name" name="name" maxlength="255" autocomplete="off" required autofocus/>
                </div>
            </div>
            @if ($doctor->exists)
                <p class="doc-hint">عند تغيير الاسم يبقى الاسم القديم ضمن الصيغ المدمجة، فتبقى سجلاته محسوبة لهذا الطبيب. السجلات نفسها لا تتغير.</p>
            @endif
        </section>
        @if (! empty($doctor->aliases))
            <section class="rec-section">
                <h6 class="rec-section__title">الصيغ المدمجة <small>حدد الصيغة التي ليست لهذا الطبيب لإزالتها</small></h6>
                <div class="rec-check-grid">
                    @foreach ($doctor->aliases as $alias)
                        <label class="rec-check">
                            <input type="checkbox" name="remove_aliases[]" value="{{ $alias }}" @checked(in_array($alias, old('remove_aliases', []), true))>
                            <span>إزالة «{{ $alias }}»</span>
                        </label>
                    @endforeach
                </div>
            </section>
        @endif
    </div>
    <div class="rec-form__foot">
        <a href="{{ route('doctors.index') }}" class="rec-btn"><i class="fe fe-x"></i> إلغاء</a>
        <button type="submit" class="rec-btn rec-btn--primary">
            <i class="fe fe-check"></i> {{ $doctor->exists ? 'حفظ التعديلات' : 'أضف' }}
        </button>
    </div>
</div>
