{{-- رؤوس أعمدة الإغلاق («مغلقة» و«الكل»)؛ $closureColumns من table.blade.php --}}
@foreach ($closureColumns as $column)
@if ($column === 'closure_reason')
<th data-column="closure_reason" data-label="سبب الإغلاق">@include('dashboard.records._th-filter', ['col' => 'closure_reason', 'label' => 'سبب الإغلاق', 'type' => 'enum', 'options' => \App\Models\Record::CLOSURE_REASONS + ['unknown' => \App\Models\Record::CLOSURE_UNKNOWN_LABEL], 'emptyOption' => false])</th>
@else
<th data-column="{{ $column }}" data-label="{{ \App\Models\ColumnProfile::COLUMNS[$column] }}">{{ \App\Models\ColumnProfile::COLUMNS[$column] }}</th>
@endif
@endforeach
