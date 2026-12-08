{{-- تبويبات الصفحات الخمس ثم «الكل» بأعدادها (خطة 2.1). $stage الصفحة الحالية، $stageCounts بدون ما لا يحق للمستخدم رؤيته. --}}
<nav class="rec-tabs" aria-label="صفحات السجلات">
    @foreach ($stageCounts as $key => $count)
        <a class="rec-tab {{ $key === $stage ? 'is-active' : '' }}" href="{{ route(\App\Models\Record::PAGE_ROUTES[$key]) }}" data-stage="{{ $key }}" @if ($key === $stage) aria-current="page" @endif>
            <span class="rec-tab__label">{{ \App\Models\Record::PAGE_LABELS[$key] }}</span>
            <span class="rec-tab__count">{{ number_format($count) }}</span>
        </a>
    @endforeach
</nav>
