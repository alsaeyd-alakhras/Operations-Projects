{{-- دفعات الصرف للأطباء. --}}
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
                <h2 class="adm-title page-title">دفعات الصرف</h2>
                <p class="adm-sub">كل عملية صرف دفعة واحدة: يُطبع كشفها أو تُلغى كاملة.</p>
            </div>
            <div class="adm-actions">
                <a class="rec-btn" href="{{ route('records.done') }}"><i class="fe fe-check-circle"></i> صرف جديد من «تم التنفيذ»</a>
            </div>
        </div>
        <div class="adm-card">
            <table class="table adm-table">
                <thead>
                    <tr>
                        <th>رقم الدفعة</th>
                        <th>تاريخ الصرف</th>
                        <th>عدد الحالات</th>
                        <th>المجموع</th>
                        <th>الملاحظة</th>
                        <th>سجّلها</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($batches as $batch)
                        <tr>
                            <td><a href="{{ route('disbursements.show', $batch->id) }}">{{ $batch->id }}</a></td>
                            <td>{{ $batch->paid_on->format('Y-m-d') }}</td>
                            <td class="adm-num">{{ number_format($batch->cases_count) }}</td>
                            <td class="adm-num">{{ number_format($batch->total) }}</td>
                            <td>{{ $batch->notes }}</td>
                            <td>{{ $batch->user_name }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="adm-empty">لا توجد دفعات صرف بعد</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $batches->links() }}
    </div>
</x-front-layout>
