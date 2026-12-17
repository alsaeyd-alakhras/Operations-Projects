{{-- حالات دفعة صرف واحدة، مع طباعة الكشف وإلغاء الدفعة. --}}
<x-front-layout>
    @push('styles')
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/records.css') }}">
        <link rel="stylesheet" href="{{ \App\Support\PublicAsset::url('css/admin-pages.css') }}">
        <script>
            try { document.documentElement.classList.toggle('rec-dark', localStorage.getItem('mode') === 'dark'); } catch (e) {}
        </script>
    @endpush
    <div class="adm-page">
        <div class="adm-head">
            <div>
                <h2 class="adm-title page-title">دفعة صرف رقم {{ $disbursement->id }}</h2>
                <p class="adm-sub">
                    {{ $disbursement->paid_on->format('Y-m-d') }} · {{ number_format($disbursement->cases_count) }} حالة · المجموع {{ number_format($disbursement->total) }} · سجّلها {{ $disbursement->user_name }}
                    @if ($disbursement->notes)<br>{{ $disbursement->notes }}@endif
                </p>
            </div>
            <div class="adm-actions">
                <a class="rec-btn" href="{{ route('disbursements.index') }}">كل الدفعات</a>
                <a class="rec-btn rec-btn--primary" href="{{ route('disbursements.print', $disbursement->id) }}" target="_blank" rel="noopener"><i class="fe fe-printer"></i> طباعة الكشف</a>
                <form action="{{ route('disbursements.destroy', $disbursement->id) }}" method="post" class="d-inline"
                      onsubmit="return confirm('إلغاء الدفعة كاملة؟ تعود حالاتها «بانتظار الصرف».');">
                    @csrf
                    @method('delete')
                    <button type="submit" class="rec-btn"><i class="fe fe-rotate-ccw"></i> إلغاء الصرف</button>
                </form>
            </div>
        </div>
        @foreach ($groups as $doctor => $rows)
            <div class="adm-card mb-3">
                <table class="table adm-table">
                    <thead>
                        <tr><th colspan="6">{{ $doctor }} · {{ number_format($rows->count()) }} حالة · {{ number_format($rows->sum('paid_amount')) }}</th></tr>
                        <tr><th>#</th><th>المريض</th><th>الهوية</th><th>العملية</th><th>التاريخ</th><th>المبلغ المصروف</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>
                                <td class="adm-idx">{{ $loop->iteration }}</td>
                                <td>{{ $row['name'] }}</td>
                                <td>{{ $row['patient_ID'] }}</td>
                                <td>{{ $row['operation'] }}</td>
                                <td>{{ substr((string) $row['date'], 0, 10) }}</td>
                                <td class="adm-num">{{ number_format((int) $row['paid_amount']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endforeach
    </div>
</x-front-layout>
