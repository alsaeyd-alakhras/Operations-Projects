{{-- رابط صفحة الاستيراد في الشريط العلوي لصفحة «جديد». $page = index | ... --}}
@if ($page === 'index')
    @can('import','App\\Models\Record')
    @if (!auth()->user()->isBranchUser())
    <li class="nav-item mx-1 d-flex align-items-center"><a class="rec-tool rec-tool--icon" id="importPage" href="{{ route('records.import.page') }}" title="استيراد من Excel" aria-label="استيراد من Excel"><i class="fe fe-upload"></i></a></li>
    @endif
    @endcan
@endif
