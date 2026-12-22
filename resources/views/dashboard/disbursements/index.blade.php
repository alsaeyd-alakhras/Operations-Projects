{{-- دفعات الصرف للأطباء: ملخص، فلتر، وجدول بأزرار عرض وتعديل وطباعة وإلغاء. --}}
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
                <h2 class="adm-title page-title">دفعات الصرف</h2>
                <p class="adm-sub">كل عملية صرف دفعة واحدة: تُعرض وتُطبع كشفاً، ويُعدَّل تاريخها وملاحظتها، أو تُلغى كاملة.</p>
            </div>
            <div class="adm-actions">
                <a class="dsb-btn dsb-btn--primary" href="{{ route('records.done', ['payment' => 'ready']) }}"><i class="fe fe-plus"></i> صرف جديد</a>
            </div>
        </div>


        <div class="dsb-stats">
            <div class="dsb-stat"><span class="dsb-stat__label">عدد الدفعات</span><span class="dsb-stat__value">{{ number_format($stats['batches']) }}</span></div>
            <div class="dsb-stat"><span class="dsb-stat__label">عدد الحالات المصروفة</span><span class="dsb-stat__value">{{ number_format($stats['cases']) }}</span></div>
            <div class="dsb-stat"><span class="dsb-stat__label">مجموع المبالغ المصروفة</span><span class="dsb-stat__value">{{ number_format($stats['total']) }}</span></div>
        </div>

        <form class="dsb-filters" method="get" action="{{ route('disbursements.index') }}">
            <div class="dsb-filters__grow"><label for="dsb-q">بحث (رقم الدفعة أو الملاحظة أو من سجّلها)</label><input id="dsb-q" type="search" name="q" value="{{ request('q') }}" maxlength="100"></div>
            <div><label for="dsb-from">من تاريخ</label><input id="dsb-from" type="date" name="from" value="{{ request('from') }}"></div>
            <div><label for="dsb-to">إلى تاريخ</label><input id="dsb-to" type="date" name="to" value="{{ request('to') }}"></div>
            <button type="submit" class="dsb-btn dsb-btn--primary"><i class="fe fe-search"></i> تطبيق</button>
            @if (request()->hasAny(['q', 'from', 'to']))<a class="dsb-btn" href="{{ route('disbursements.index') }}"><i class="fe fe-x"></i> مسح</a>@endif
        </form>

        <div class="dsb-card">
            <div class="dsb-scroll">
                <table class="dsb-table">
                    <thead>
                        <tr>
                            <th>رقم الدفعة</th>
                            <th>تاريخ الصرف</th>
                            <th class="dsb-num">عدد الحالات</th>
                            <th class="dsb-num">المجموع</th>
                            <th>الملاحظة</th>
                            <th>سجّلها</th>
                            <th>الإجراءات</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($batches as $batch)
                            <tr>
                                <td class="dsb-id">#{{ $batch->id }}</td>
                                <td>{{ $batch->paid_on->format('Y-m-d') }}</td>
                                <td class="dsb-num">{{ number_format($batch->cases_count) }}</td>
                                <td class="dsb-num">{{ number_format($batch->total) }}</td>
                                <td class="dsb-note">{{ $batch->notes ?: '—' }}</td>
                                <td>{{ $batch->user_name }}</td>
                                <td>
                                    <div class="dsb-actions">
                                        <a class="dsb-btn dsb-btn--view" href="{{ route('disbursements.show', $batch->id) }}"><i class="fe fe-eye"></i> عرض</a>
                                        <a class="dsb-btn" href="{{ route('disbursements.edit', $batch->id) }}"><i class="fe fe-edit"></i> تعديل</a>
                                        <a class="dsb-btn" href="{{ route('disbursements.print', $batch->id) }}" target="_blank" rel="noopener"><i class="fe fe-printer"></i> طباعة</a>
                                        <form class="dsb-form" action="{{ route('disbursements.destroy', $batch->id) }}" method="post" onsubmit="return confirm('إلغاء الدفعة رقم {{ $batch->id }} كاملة؟ تعود حالاتها «تم التنفيذ» بانتظار الصرف.');">
                                            @csrf
                                            @method('delete')
                                            <button type="submit" class="dsb-btn dsb-btn--danger"><i class="fe fe-rotate-ccw"></i> إلغاء</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="dsb-empty">لا توجد دفعات صرف{{ request()->hasAny(['q', 'from', 'to']) ? ' مطابقة للبحث' : ' بعد' }}</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
        <div class="dsb-pager">{{ $batches->links() }}</div>
    </div>
</x-front-layout>
