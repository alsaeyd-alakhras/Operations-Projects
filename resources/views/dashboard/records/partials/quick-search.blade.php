{{--
    بحث سريع بجانب التبويبات: اسم المريض والعملية. يكتب في فلتري العمودين name و operation نفسيهما
    (public/js/records/quick-search.js)، فيشمل السنوات كلها ويسري على التصدير والطباعة.
--}}
@php
    $quickColumns = auth()->user()->allowedRecordColumns();
    $quickAllowed = fn (string $column) => $quickColumns === null || in_array($column, $quickColumns, true);
    $quickOperations = collect($operations)->filter(fn ($value) => filled($value))->unique()->sort()->values();
@endphp
@if ($quickAllowed('name') || $quickAllowed('operation'))
    <div class="rec-quick" role="search">
        @if ($quickAllowed('name'))
            <input type="search" id="rec-quick-name" class="rec-quick__input" placeholder="اسم المريض..." aria-label="بحث باسم المريض" autocomplete="off">
        @endif
        @if ($quickAllowed('operation'))
            <div class="rec-quick__operation">
                <select id="rec-quick-operation" aria-label="بحث بالعملية">
                    <option value="">العملية...</option>
                    @foreach ($quickOperations as $operation)
                        <option value="{{ $operation }}">{{ $operation }}</option>
                    @endforeach
                </select>
            </div>
        @endif
    </div>
@endif
