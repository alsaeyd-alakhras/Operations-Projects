{{-- تعديل بيانات دفعة صرف: التاريخ والملاحظة فقط. --}}
<x-front-layout>
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/disbursements.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    <div class="adm-page dsb">
        <div class="adm-head">
            <div>
                <h2 class="adm-title page-title">تعديل دفعة الصرف رقم {{ $disbursement->id }}</h2>
                <p class="adm-sub">{{ number_format($disbursement->cases_count) }} حالة · المجموع {{ number_format($disbursement->total) }}</p>
            </div>
            <div class="adm-actions dsb-actions">
                <a class="dsb-btn" href="{{ route('disbursements.show', $disbursement->id) }}"><i class="fe fe-eye"></i> عرض الدفعة</a>
            </div>
        </div>
        <div class="dsb-card dsb-formcard">
            <form action="{{ route('disbursements.update', $disbursement->id) }}" method="post">
                @csrf
                @method('put')
                <div class="dsb-field">
                    <label for="paid_on">تاريخ الصرف</label>
                    <input type="date" id="paid_on" name="paid_on" value="{{ old('paid_on', $disbursement->paid_on->format('Y-m-d')) }}" max="{{ now()->format('Y-m-d') }}" required>
                    @error('paid_on')<div class="dsb-error">{{ $message }}</div>@enderror
                </div>
                <div class="dsb-field">
                    <label for="notes">ملاحظة (اختيارية)</label>
                    <textarea id="notes" name="notes" rows="4" maxlength="2000">{{ old('notes', $disbursement->notes) }}</textarea>
                    @error('notes')<div class="dsb-error">{{ $message }}</div>@enderror
                </div>
                <p class="dsb-field"><small>لا تتغير الحالات ولا المبالغ من هنا. لتغييرها ألغِ الدفعة من صفحة الدفعات ثم سجّل صرفاً جديداً.</small></p>
                <div class="dsb-actions">
                    <button type="submit" class="dsb-btn dsb-btn--primary"><i class="fe fe-check"></i> حفظ التعديلات</button>
                    <a class="dsb-btn" href="{{ route('disbursements.show', $disbursement->id) }}"><i class="fe fe-x"></i> إلغاء</a>
                </div>
            </form>
        </div>
    </div>
</x-front-layout>
