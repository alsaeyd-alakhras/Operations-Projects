{{-- تقرير دفعة صرف: بياناتها، ملخص حسب الطبيب، وتفاصيل الحالات لكل طبيب. --}}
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
                <h2 class="adm-title page-title">دفعة صرف رقم {{ $disbursement->id }}</h2>
                <p class="adm-sub">تقرير الصرف للأطباء بتاريخ {{ $disbursement->paid_on->format('Y-m-d') }}</p>
            </div>
            <div class="adm-actions dsb-actions">
                <a class="dsb-btn" href="{{ route('disbursements.index') }}"><i class="fe fe-list"></i> كل الدفعات</a>
                <a class="dsb-btn" href="{{ route('disbursements.edit', $disbursement->id) }}"><i class="fe fe-edit"></i> تعديل</a>
                <a class="dsb-btn dsb-btn--primary" href="{{ route('disbursements.print', $disbursement->id) }}" target="_blank" rel="noopener"><i class="fe fe-printer"></i> طباعة الكشف</a>
                <form class="dsb-form" action="{{ route('disbursements.destroy', $disbursement->id) }}" method="post" onsubmit="return confirm('إلغاء الدفعة كاملة؟ تعود حالاتها «تم التنفيذ» بانتظار الصرف.');">
                    @csrf
                    @method('delete')
                    <button type="submit" class="dsb-btn dsb-btn--danger"><i class="fe fe-rotate-ccw"></i> إلغاء الصرف</button>
                </form>
            </div>
        </div>


        <div class="dsb-card">
            <dl class="dsb-meta m-0">
                <div class="dsb-meta__item"><dt>رقم الدفعة</dt><dd>#{{ $disbursement->id }}</dd></div>
                <div class="dsb-meta__item"><dt>تاريخ الصرف</dt><dd>{{ $disbursement->paid_on->format('Y-m-d') }}</dd></div>
                <div class="dsb-meta__item"><dt>عدد الحالات</dt><dd>{{ number_format($disbursement->cases_count) }}</dd></div>
                <div class="dsb-meta__item"><dt>مجموع المبلغ</dt><dd>{{ number_format($disbursement->total) }}</dd></div>
                <div class="dsb-meta__item"><dt>عدد الأطباء</dt><dd>{{ number_format($summary->count()) }}</dd></div>
                <div class="dsb-meta__item"><dt>سجّلها</dt><dd>{{ $disbursement->user_name }}</dd></div>
                <div class="dsb-meta__item"><dt>وقت التسجيل</dt><dd>{{ $disbursement->created_at?->format('Y-m-d H:i') }}</dd></div>
                <div class="dsb-meta__item dsb-meta__item--wide"><dt>الملاحظة</dt><dd>{{ $disbursement->notes ?: '—' }}</dd></div>
            </dl>
        </div>

        <h3 class="dsb-section-title">ملخص حسب الطبيب</h3>
        <div class="dsb-card dsb-card--narrow">
            <div class="dsb-scroll">
                <table class="dsb-table">
                    <thead><tr><th>الطبيب</th><th class="dsb-num">عدد الحالات</th><th class="dsb-num">المبلغ</th></tr></thead>
                    <tbody>
                        @foreach ($summary as $line)
                            <tr><td>{{ $line['doctor'] }}</td><td class="dsb-num">{{ number_format($line['count']) }}</td><td class="dsb-num">{{ number_format($line['total']) }}</td></tr>
                        @endforeach
                    </tbody>
                    <tfoot><tr><td>المجموع</td><td class="dsb-num">{{ number_format($summary->sum('count')) }}</td><td class="dsb-num">{{ number_format($summary->sum('total')) }}</td></tr></tfoot>
                </table>
            </div>
        </div>

        <h3 class="dsb-section-title">تفاصيل الحالات</h3>
        @foreach ($groups as $doctor => $rows)
            <div class="dsb-card">
                <div class="dsb-card__head"><span>{{ $doctor }}</span><small>{{ number_format($rows->count()) }} حالة · المجموع {{ number_format($rows->sum('paid_amount')) }}</small></div>
                <div class="dsb-scroll">
                    <table class="dsb-table">
                        <thead><tr><th>#</th><th>المريض</th><th>الهوية</th><th>العملية</th><th>التاريخ</th><th class="dsb-num">المبلغ المصروف</th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $loop->iteration }}</td>
                                    <td>{{ $row['name'] }}</td>
                                    <td>{{ $row['patient_ID'] }}</td>
                                    <td>{{ $row['operation'] }}</td>
                                    <td>{{ substr((string) $row['date'], 0, 10) }}</td>
                                    <td class="dsb-num">{{ number_format((int) $row['paid_amount']) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endforeach
    </div>
</x-front-layout>
