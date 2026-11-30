<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Services\RecordWorkflow;
use App\Support\RecordRules;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\Rule;

/** نموذج السجل: بيانات الإضافة، الحفظ، بيانات التعديل، التحديث. قواعد المسار في RecordWorkflow. */
class RecordFormController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** الحقول التي تقبلها الإضافة والتعديل من الطلب (حقول الإدارة والمكتب لها مساراتها وصلاحياتها). */
    private const RECORD_FIELDS = ['done', 'date', 'name', 'financier_number', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'notes', 'notes_2', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id'];

    public function __construct(private readonly RecordWorkflow $workflow)
    {
    }

    public function create(Request $request)
    {
        $this->authorize('create', Record::class);
        $this->denyBranchUser($request);
        $record = new Record();
        if($request->ajax()) {
            $record->date = Carbon::now()->format('Y-m-d');
            $record->user = $record->user;
            return response()->json($record);
        }
        // return view('dashboard.projects.allocations.create', compact('allocation'));
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->authorize('create', Record::class);
        $this->denyBranchUser($request);
        $this->normalizeSocialFields($request);
        $fields = $this->writableFields($request);
        $request->validate(RecordRules::only(RecordRules::forLegacy(), $fields));

        $data = $request->only($fields);
        $this->workflow->assertNewRecordNotDone($data);
        $data = $this->workflow->newRecordAttributes($data);
        // بلا صلاحية «تاريخ السجل» (أو بدون عمود التاريخ): تاريخ اليوم
        if (! in_array('date', $fields, true)) {
            $data['date'] = Carbon::now()->format('Y-m-d');
        }
        $record = Record::create($data + [
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
        if($request->ajax()) {
            return response()->json(['message' => 'تم الإضافة بنجاح'] + RecordWorkflow::saveSummary($record, null));
        }
        return redirect()->back()->with('success', 'تم إضافة مريض جديد بنجاح');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, Record $record)
    {
        $this->authorize('update', Record::class);
        $allowed = $request->user()->allowedRecordColumns();
        if ($allowed !== null) {
            // مستخدم مقيّد: لا يحصل إلا على الحقول المسموحة له + ما يلزم لنافذة التعديل (يستحق، ملاحظات الفرع)
            abort_unless($request->ajax(), 403);
            $map = ['eligible_label' => 'eligible', 'branch_name' => 'branch_id', 'management_status' => 'management_status'];
            $keys = ['id', 'name', 'eligible', 'branch_notes', 'branch_id'];
            foreach ($allowed as $column) {
                $keys[] = $map[$column] ?? $column;
            }
            if ($request->user()->can('management', Record::class)) {
                $keys[] = 'management_status';
                $keys[] = 'management_notes';
            }
            return response()->json(array_merge($record->only(array_diff(array_unique($keys), $this->deniedFinancialFields())), $record->consentRowData($request->user())));
        }
        if($request->ajax()) {
            $record->user = $record->user;
            return response()->json(array_merge($record->makeHidden($this->deniedFinancialFields())->toArray(), $record->consentRowData($request->user())));
        }
        // التعديل من نافذة الجدول فقط؛ لا توجد صفحة تعديل مستقلة
        return redirect()->route('records.index');
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Record $record)
    {
        $this->authorize('update', Record::class);
        $previousStage = $record->stage;

        if ($request->user()->isBranchUser()) {
            // يوزر الفرع: يعدّل "يستحق" وملاحظات الفرع فقط، وأي حقل آخر يُتجاهل
            $input = $request->validate([
                'eligible' => ['nullable', 'boolean'],
                'branch_notes' => ['nullable', 'string', 'max:2000'],
            ]);
        } else {
            // يُكتب فقط ما أُرسل ومسموح للمستخدم تعديله؛ ما عداه يبقى كما هو
            $this->normalizeSocialFields($request);
            $fields = $this->writableFields($request);
            $request->validate(RecordRules::only(RecordRules::forLegacy(), $fields));

            $data = $request->only($fields);
            $input = Arr::only($data, Record::WORKFLOW_FIELDS);
            $record->fill(Arr::except($data, Record::WORKFLOW_FIELDS));
        }

        $this->workflow->apply($record, $input + $this->managementFields($request), $request->user())->save();

        if($request->ajax()) {
            return response()->json(['message' => 'تم التحديث بنجاح'] + RecordWorkflow::saveSummary($record, $previousStage));
        }
        return redirect()->route('records.index')->with('success', 'تم تعديل بيانات المريض');
    }

    /** حقول موافقة الإدارة تُقبل فقط من مستخدم يملك صلاحية records.management، وإلا تُتجاهل. */
    private function managementFields(Request $request): array
    {
        if (! $request->user()->can('management', Record::class) || ! $request->hasAny(['management_status', 'management_notes'])) {
            return [];
        }
        // validate يرجع الحقول المرسلة فقط: غير المرسل لا يُمسح
        return $request->validate([
            'management_status' => ['nullable', Rule::in(array_keys(Record::MANAGEMENT_STATUSES))],
            'management_notes' => ['nullable', 'string', 'max:2000'],
        ]);
    }

    /** الحقول التي يحق للمستخدم كتابتها: أعمدته المسموحة، والمالية و«تاريخ السجل» بصلاحيتيهما. */
    private function writableFields(Request $request): array
    {
        return array_values(array_filter(self::RECORD_FIELDS, fn (string $field) =>
            $this->columnAllowed($field === 'branch_id' ? 'branch_name' : $field)
            && ($field !== 'date' || $request->user()->can('date', Record::class))));
    }

    private function normalizeSocialFields(Request $request): void
    {
        $request->merge(collect(['displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id'])
            ->filter(fn ($field) => $request->exists($field))
            ->mapWithKeys(fn ($field) => [$field => $request->input($field) === '' ? null : $request->input($field)])
            ->all());
    }
}
