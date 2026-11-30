{{-- تبويبات الممولين: $tab = current | archived | orphans، $tabCounts --}}
<nav class="fin-tabs" aria-label="أقسام الممولين">
    @foreach ([
        'current' => ['label' => 'الحاليين', 'icon' => 'fe-dollar-sign', 'url' => route('financiers.index')],
        'archived' => ['label' => 'الأرشيف', 'icon' => 'fe-archive', 'url' => route('financiers.index', ['archive' => 1])],
        'orphans' => ['label' => 'أرقام في السجلات بدون ممول', 'icon' => 'fe-alert-circle', 'url' => route('financiers.orphans')],
    ] as $key => $item)
        <a class="fin-tab {{ $tab === $key ? 'is-active' : '' }}" href="{{ $item['url'] }}" @if ($tab === $key) aria-current="page" @endif>
            <i class="fe {{ $item['icon'] }}"></i>
            <span>{{ $item['label'] }}</span>
            <b>{{ number_format($tabCounts[$key]) }}</b>
        </a>
    @endforeach
</nav>
