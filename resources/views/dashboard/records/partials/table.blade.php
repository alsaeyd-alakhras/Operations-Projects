{{-- ترتيب خلايا thead و tfoot يطابق مصفوفة الأعمدة في public/js/records/table.js --}}
<table id="records-table" class="table table-striped table-hover sticky" style="width:100%">
<thead>
<tr>
<th class="text-white text-center" data-label="الترقيم">#</th>
<th>@include('dashboard.records._th-filter', ['col' => 'done', 'label' => 'تمت', 'type' => 'bool'])</th>
@if ($stage === \App\Models\Record::PAGE_ALL)
<th>@include('dashboard.records._th-filter', ['col' => 'page_stage', 'label' => 'الصفحة', 'type' => 'enum', 'options' => \App\Models\Record::STAGES, 'emptyOption' => false])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'archive_state', 'label' => 'الأرشفة', 'type' => 'enum', 'options' => ['0' => 'غير مؤرشفة', '1' => 'مؤرشفة'], 'emptyOption' => false])</th>
@endif
<th>@include('dashboard.records._th-filter', ['col' => 'date', 'label' => 'التاريخ', 'type' => 'date'])</th>
<th class="sticky">@include('dashboard.records._th-filter', ['col' => 'name', 'label' => 'اسم المريض', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'financier', 'label' => 'اسم الممول', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'financier_number', 'label' => 'رقم الممول', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'age', 'label' => 'العمر', 'type' => 'range'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'patient_ID', 'label' => 'رقم الهوية', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'phone_number1', 'label' => 'جوال 1', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'phone_number2', 'label' => 'جوال 2', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'operation', 'label' => 'العملية', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'doctor', 'label' => 'الطبيب', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'eligible', 'label' => 'يستحق', 'type' => 'bool'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'branch_name', 'label' => 'الفرع', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'branch_notes', 'label' => 'ملاحظات الفرع', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'management_status', 'label' => 'موافقة الإدارة', 'type' => 'enum', 'options' => \App\Models\Record::MANAGEMENT_STATUSES])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'nomination_source', 'label' => 'جهة الترشيح', 'type' => 'enum', 'options' => \App\Models\Record::NOMINATION_SOURCES])</th>
@include('dashboard.records.partials.consent-th')
<th>@include('dashboard.records._th-filter', ['col' => 'amount', 'label' => 'التكلفة', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'doctor_share', 'label' => 'حصة الطبيب', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'anesthesia', 'label' => 'طبيب التخدير', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'anesthesiologists_share', 'label' => 'حصة التخدير', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'bed', 'label' => 'المبيت', 'type' => 'list'])</th>
@if (\App\Models\Record::showsPrivate())
<th>@include('dashboard.records._th-filter', ['col' => 'private', 'label' => 'خاص', 'type' => 'list'])</th>
@endif
<th>@include('dashboard.records._th-filter', ['col' => 'address', 'label' => 'العنوان الحالي', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'displacement_address', 'label' => 'العنوان السابق', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'displacement_status', 'label' => 'حالة النزوح والسكن وتضرر البيت', 'type' => 'enum', 'options' => \App\Models\Record::DISPLACEMENT_STATUSES])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'income_status', 'label' => 'مصادر الدخل والوضع المالي', 'type' => 'enum', 'options' => \App\Models\Record::INCOME_STATUSES])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'family_burden', 'label' => 'حجم الأسرة والحالات الخاصة', 'type' => 'enum', 'options' => \App\Models\Record::FAMILY_BURDENS])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'distributed', 'label' => 'تم التوزيع', 'type' => 'bool'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'notes', 'label' => 'ملاحظات', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'notes_2', 'label' => 'ملاحظات ثانوية', 'type' => 'list'])</th>
<th>@include('dashboard.records._th-filter', ['col' => 'user_name', 'label' => 'المستخدم', 'type' => 'list'])</th>
<th class="rec-actions">إجراءات</th>
</tr>
</thead>
<tfoot>
<tr>
<td class="text-white opacity-8 text-center" id="count_records"></td>
<td></td>
@if ($stage === \App\Models\Record::PAGE_ALL)
<td></td>
<td></td>
@endif
<td></td>
<td class='sticky text-right'>المجموع</td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
@include('dashboard.records.partials.consent-tf')
<td class='text-white' id="total_amount"></td>
<td class='text-white' id="total_doctor_share"></td>
<td></td>
<td class='text-white' id="total_anesthesiologists_share"></td>
<td class='text-white' id="total_bed"></td>
@if (\App\Models\Record::showsPrivate())
<td class='text-white' id="total_private"></td>
@endif
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td></td>
<td class="rec-actions"></td>
</tr>
</tfoot>
</table>
