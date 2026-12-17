{{-- رؤوس أعمدة القبض والصرف («تم التنفيذ» و«مكتملة» و«الكل»)؛ $paymentColumns من table.blade.php --}}
@foreach ($paymentColumns as $column)
@if ($column === 'funded')
<th data-column="funded" data-label="قبض المال">@include('dashboard.records._th-filter', ['col' => 'funded', 'label' => 'قبض المال', 'type' => 'bool', 'emptyOption' => false])</th>
@elseif ($column === 'paid')
<th data-column="paid" data-label="الصرف">@include('dashboard.records._th-filter', ['col' => 'paid', 'label' => 'الصرف', 'type' => 'enum', 'options' => ['1' => 'مصروفة', '0' => 'لم تُصرف'], 'emptyOption' => false])</th>
@else
<th data-column="paid_amount" data-label="المبلغ المصروف">المبلغ المصروف</th>
@endif
@endforeach
