<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordWorkflow;
use App\Support\RecordRules;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** نموذج السجل: بيانات الإضافة، الحفظ، بيانات التعديل، التحديث. قواعد المسار في RecordWorkflow. */
class RecordFormController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** الحقول التي تقبلها الإضافة والتعديل من الطلب (حقول الإدارة والمكتب لها مساراتها وصلاحياتها). */
    private const RECORD_FIELDS = ['done', 'date', 'name', 'financier_number', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'notes', 'notes_2', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id', 'nomination_source'];

    /** حقول تُقارن قيمتها كرقم عند فحص «هل تغيرت» (غيرها يُقارن كنص حتى لا يضيع صفر في أول الهوية أو الجوال). */
    private const NUMERIC_FIELDS = ['done', 'amount', 'doctor_share', 'anesthesiologists_share', 'bed', 'private', 'distributed', 'branch_id'];

    public const REASON_ORGANISATION_NEEDS_NUMBER = 'اختيار «مؤسسة» يحتاج صلاحية «تحديد رقم الممول للحالة»';

    public const REASON_UNKNOWN_ORGANISATION = 'اختر المؤسسة من القائمة أو أضفها';

    public const REASON_HIDDEN_REQUIRED = 'لا يمكنك إضافة حالة لأن ملف أعمدتك يخفي حقولاً إجبارية: ';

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
            // الافتراضي للسجل الجديد فقط؛ السجل القديم لا يأخذ جهة ترشيح من النموذج
            $record->nomination_source = Record::SOURCE_SECRETARIAT;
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
        $this->assertRequiredFieldsWritable($fields);
        $this->validateFields($request->all(), RecordRules::only(RecordRules::for(null), $fields));

        $data = $request->only($fields);
        $this->workflow->assertNewRecordNotDone($data);
        $data = $this->workflow->newRecordAttributes($data);
        $this->assertKnownFinancier($data['financier_number'] ?? null);
        $this->assertOrganisation($data['nomination_source'], $data['financier_number'] ?? null, $fields);
        // بلا صلاحية «تاريخ السجل» (أو بدون عمود التاريخ): تاريخ اليوم
        if (! in_array('date', $fields, true)) {
            $data['date'] = Carbon::now()->format('Y-m-d');
        }
        $record = Record::create($data + [
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
        // طبيب جديد كُتب في النموذج يدخل قائمة الأطباء؛ نص السجل يبقى كما كُتب
        if (in_array('doctor', $fields, true)) {
            Doctor::findOrCreateByName($record->doctor, $request->user()->id);
        }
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
        $this->authorizeArchive((int) $record->archived);
        $user = $request->user();
        $allowed = $user->allowedRecordColumns();
        if ($allowed !== null) {
            // مستخدم مقيّد: لا يحصل إلا على الحقول المسموحة له، ومستخدم الفرع على رده (يستحق، ملاحظات الفرع)
            abort_unless($request->ajax(), 403);
            $map = ['eligible_label' => 'eligible', 'branch_name' => 'branch_id', 'management_status' => 'management_status'];
            $keys = $user->isBranchUser() ? ['id', 'name', 'eligible', 'branch_notes', 'branch_id'] : ['id', 'name'];
            foreach ($allowed as $column) {
                $keys[] = $map[$column] ?? $column;
            }
            if ($user->can('management', Record::class)) {
                $keys[] = 'management_status';
                $keys[] = 'management_notes';
            }
            return response()->json(array_merge($record->only(array_diff(array_unique($keys), $this->deniedFinancialFields())), $record->consentRowData($user), $this->formState($record, $user)));
        }
        if($request->ajax()) {
            $record->user = $record->user;
            return response()->json(array_merge($record->makeHidden($this->deniedFinancialFields())->toArray(), $record->consentRowData($user), $this->formState($record, $user)));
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
        [$record, $previousStage, $changed] = RecordWorkflow::withLock($record, fn (Record $locked) => $this->applyUpdate($request, $locked));

        if (array_key_exists('doctor', $changed)) {
            Doctor::findOrCreateByName($record->doctor, $request->user()->id);
        }

        if($request->ajax()) {
            return response()->json(['message' => 'تم التحديث بنجاح'] + RecordWorkflow::saveSummary($record, $previousStage));
        }
        return redirect()->route('records.index')->with('success', 'تم تعديل بيانات المريض');
    }

    /** يطبق الطلب على السجل المقفل ويحفظه. يرجع [السجل، صفحته قبل الحفظ، الحقول التي تغيرت]. */
    private function applyUpdate(Request $request, Record $record): array
    {
        $this->authorizeArchive((int) $record->archived);
        $previousStage = $record->stage;
        $changed = [];

        if ($request->user()->isBranchUser()) {
            // يوزر الفرع: يعدّل "يستحق" وملاحظات الفرع فقط، وأي حقل آخر يُتجاهل
            $input = $this->validateFields($request->all(), [
                'eligible' => ['nullable', 'boolean'],
                'branch_notes' => ['nullable', 'string', 'max:2000'],
            ], ['eligible' => 'يستحق', 'branch_notes' => 'ملاحظات الفرع']);
        } else {
            // يُكتب فقط ما أُرسل ومسموح للمستخدم تعديله وتغيرت قيمته؛ ما عداه يبقى كما هو بنصه
            $this->normalizeSocialFields($request);
            $fields = $this->writableFields($request);
            $changed = $this->changedFields($record, $request->only($fields));
            $this->validateUpdate($record, $changed, $fields);

            $input = Arr::only($changed, Record::WORKFLOW_FIELDS);
            $record->fill(Arr::except($changed, Record::WORKFLOW_FIELDS));
        }

        $this->workflow->apply($record, $input + $this->managementFields($request), $request->user())->save();

        return [$record, $previousStage, $changed];
    }

    /**
     * السجل القديم: قواعد اليوم على ما تغير فقط، فيُحفظ كما هو دون إجباره على النواقص.
     * السجل الجديد (أو قديم اختيرت له جهة ترشيح): القواعد الكاملة على حالته بعد الحفظ،
     * أي القيم المرسلة فوق الحالية، ولما يحق للمستخدم كتابته فقط.
     */
    private function validateUpdate(Record $record, array $changed, array $fields): void
    {
        $source = $changed['nomination_source'] ?? $record->nomination_source;

        if (blank($source)) {
            $this->validateFields($changed, RecordRules::only(RecordRules::forLegacy(), array_keys($changed)));
            $this->assertKnownFinancier($changed['financier_number'] ?? null);

            return;
        }

        $effective = array_merge(Arr::only($record->getAttributes(), $fields), $changed);
        $rules = RecordRules::only(RecordRules::forNew(), $fields);
        // فرع فارغ ومقفل بقرار الإدارة لا يمكن تعبئته، فلا يُشترط
        if (! $record->hasBranch() && $record->isBranchFieldLocked()) {
            unset($rules['branch_id']);
        }
        $this->validateFields($effective, $rules);
        // الرقم المتغير فقط: رقم قديم بلا ممول يبقى محفوظاً كما هو
        $this->assertKnownFinancier($changed['financier_number'] ?? null);

        if (array_key_exists('nomination_source', $changed) || array_key_exists('financier_number', $changed)) {
            $this->assertOrganisation($source, $effective['financier_number'] ?? $record->financier_number, $fields);
        }
    }

    /**
     * لا تُضاف حالة ناقصة: إذا أخفى ملف أعمدة المستخدم حقلاً إجبارياً فلا يضيف.
     * التاريخ وجهة الترشيح يأخذان قيمة افتراضية فلا يمنعان.
     *
     * @throws ValidationException
     */
    private function assertRequiredFieldsWritable(array $fields): void
    {
        $hidden = array_diff(RecordRules::REQUIRED, $fields, ['date', 'nomination_source']);
        if ($hidden === []) {
            return;
        }

        throw ValidationException::withMessages(['name' => self::REASON_HIDDEN_REQUIRED.implode('، ', array_values(Arr::only(RecordRules::attributes(), $hidden)))]);
    }

    /** رقم الممول يُختار من الموجودين فقط. الفراغ مسموح (إزالة الربط). @throws ValidationException */
    private function assertKnownFinancier(mixed $number): void
    {
        if (blank($number) || (is_scalar($number) && Financier::numberExists($number))) {
            return;
        }

        throw ValidationException::withMessages(['financier_number' => self::REASON_UNKNOWN_ORGANISATION]);
    }

    /** «مؤسسة» هي ممول موجود: رقمه من القائمة أو أُضيف من النموذج. @throws ValidationException */
    private function assertOrganisation(mixed $source, mixed $number, array $fields): void
    {
        if ($source !== Record::SOURCE_INSTITUTION || Financier::numberExists($number)) {
            return;
        }

        throw ValidationException::withMessages(in_array('financier_number', $fields, true)
            ? ['financier_number' => self::REASON_UNKNOWN_ORGANISATION]
            : ['nomination_source' => self::REASON_ORGANISATION_NEEDS_NUMBER]);
    }

    /** المرسل الذي يختلف فعلاً عن المحفوظ. جهة الترشيح المرسلة فارغة لا تُعد تغييراً (لا تُفرَّغ). */
    private function changedFields(Record $record, array $sent): array
    {
        $current = $record->getAttributes();
        $changed = array_filter($sent, fn (mixed $value, string $field) => ! $this->isSameValue($field, $current[$field] ?? null, $value), ARRAY_FILTER_USE_BOTH);

        if (array_key_exists('nomination_source', $changed) && blank($changed['nomination_source'])) {
            unset($changed['nomination_source']);
        }

        return $changed;
    }

    /** الفراغات الطرفية وفواصل الأسطر التي يغيرها المتصفح أو الـ middleware ليست تعديلاً. */
    private function isSameValue(string $field, mixed $current, mixed $sent): bool
    {
        if (is_array($sent)) {
            return false;
        }
        $text = fn (mixed $value) => Str::trim(str_replace(["\r", "\n"], '', (string) (is_bool($value) ? (int) $value : $value)));
        [$current, $sent] = [$text($current), $text($sent)];

        return $current === $sent
            || (in_array($field, self::NUMERIC_FIELDS, true) && is_numeric($current) && is_numeric($sent) && (float) $current === (float) $sent);
    }

    private function validateFields(array $data, array $rules, array $attributes = []): array
    {
        return Validator::make($data, $rules, RecordRules::messages(), $attributes + RecordRules::attributes())->validate();
    }

    /** ما تحتاجه النافذة لتعطيل الحقول المقفلة مع سبب القفل. */
    private function formState(Record $record, User $user): array
    {
        return ['workflow' => ['legacy' => $record->isLegacy()] + Arr::only(RecordWorkflow::rowFlags($record, $user), ['branch_locked', 'reply_block', 'done_block', 'decision_block'])];
    }

    /** حقول موافقة الإدارة تُقبل فقط من مستخدم يملك صلاحية records.management، وإلا تُتجاهل. */
    private function managementFields(Request $request): array
    {
        if (! $request->user()->can('management', Record::class) || ! $request->hasAny(['management_status', 'management_notes'])) {
            return [];
        }
        // validate يرجع الحقول المرسلة فقط: غير المرسل لا يُمسح
        return $this->validateFields($request->all(), [
            'management_status' => ['nullable', Rule::in(array_keys(Record::MANAGEMENT_STATUSES))],
            'management_notes' => ['nullable', 'string', 'max:2000'],
        ], ['management_status' => 'موافقة الإدارة', 'management_notes' => 'ملاحظات الإدارة']);
    }

    /** الحقول التي يحق للمستخدم كتابتها: أعمدته المسموحة، والمالية و«تاريخ السجل» ورقم الممول بصلاحياتها. */
    private function writableFields(Request $request): array
    {
        return array_values(array_filter(self::RECORD_FIELDS, fn (string $field) =>
            $this->columnAllowed($field === 'branch_id' ? 'branch_name' : $field)
            && ($field !== 'private' || Record::showsPrivate())
            && ($field !== 'date' || $request->user()->can('date', Record::class))
            && ($field !== 'financier_number' || $this->mayAssignFinancier())));
    }

    private function normalizeSocialFields(Request $request): void
    {
        $request->merge(collect(['displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id'])
            ->filter(fn ($field) => $request->exists($field))
            ->mapWithKeys(fn ($field) => [$field => $request->input($field) === '' ? null : $request->input($field)])
            ->all());
    }
}
