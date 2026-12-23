<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Disbursement;
use App\Models\Doctor;
use App\Models\Record;
use App\Services\DisbursementService;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;

/** صرف الأطباء: المعاينة والتسجيل، دفعات الصرف وكشفها وإلغاؤها، وأعداد شرائح «تم التنفيذ». */
class DisbursementController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** أقصى أرقام هويات في لصقة واحدة. */
    private const MAX_PASTED = 5000;

    public function __construct(private DisbursementService $service) {}

    /** أعداد الشرائح بنفس فلاتر الجدول الحالية (لغير الفروع). */
    public function counts(Request $request)
    {
        $this->authorize('view', Record::class);
        $this->denyBranchUser($request);

        $counts = [];
        foreach (['all' => null] + array_combine(array_keys(Record::PAYMENT_FILTERS), array_keys(Record::PAYMENT_FILTERS)) as $key => $payment) {
            $request->merge(['payment' => $payment]);
            $counts[$key] = app(RecordController::class)->selectionQuery($request)->count();
        }

        return response()->json(['counts' => $counts]);
    }

    /**
     * ملخص ما سيُصرف قبل التأكيد.
     * mode: ids (محدد من الجدول)، filter (كل المطابق للفلتر)، patients (أرقام هويات ملصقة).
     */
    public function preview(Request $request)
    {
        $this->authorizePayer($request);
        $mode = $request->validate(['mode' => ['required', Rule::in(['ids', 'filter', 'patients'])]])['mode'];
        $seesClosed = $request->user()->can('archive', Record::class);
        $extra = ['not_found' => [], 'multiple' => [], 'matched' => null];
        $hiddenClosed = collect();

        if ($mode === 'filter') {
            $records = app(RecordController::class)->selectionQuery($request)->get()->unique('id')->values();
            $extra['matched'] = $records->count();
        } elseif ($mode === 'ids') {
            $records = Record::query()->whereIn('records.id', $this->ids($request))
                ->when(! $seesClosed, fn ($query) => $query->where('records.archived', 0))
                ->orderBy('records.date')->orderBy('records.id')->get();
        } else {
            abort_unless($this->columnAllowed('patient_ID'), 403);
            [$records, $hiddenClosed, $extra['not_found']] = $this->byPatientIds($request, $seesClosed);
        }

        $plan = $this->service->plan($records);
        if ($mode === 'patients') {
            $extra['multiple'] = $plan['eligible']->countBy(fn (Record $record) => trim($record->patient_ID))
                ->filter(fn (int $count) => $count > 1)->keys()->map(fn ($id) => (string) $id)->all();
        }

        return response()->json([
            'cases' => $plan['eligible']->map(fn (Record $record) => $this->caseRow($record) + ['funded' => $record->isFunded()])->all(),
            'excluded' => $plan['excluded']->map(fn (Record $record) => $this->caseRow($record) + ['reason' => DisbursementService::blockReason($record)])
                ->concat($hiddenClosed)->values()->all(),
            'by_doctor' => $this->columnAllowed('doctor') ? $plan['by_doctor'] : [],
            'count' => $plan['count'],
            'total' => $plan['total'],
            'signature' => $plan['signature'],
        ] + $extra);
    }

    /** أرقام كل ما يطابق الفلتر الحالي عبر الصفحات ولم يُصرف بعد (نفس ما تحدده مربعات الصفوف)، لزر «تحديد الكل». سبب الاستبعاد يظهر في المعاينة. */
    public function selectable(Request $request)
    {
        $this->authorizePayer($request);
        $records = app(RecordController::class)->selectionQuery($request)->get()->unique('id')->values();
        $open = $records->filter(fn (Record $record) => ! $record->disbursement_id);

        return response()->json(['ids' => $open->pluck('id')->values()->all(), 'matched' => $records->count()]);
    }

    public function store(Request $request)
    {
        $this->authorizePayer($request);
        $data = $request->validate([
            'ids' => ['required', 'string'],
            'expected_count' => ['required', 'integer', 'min:1'],
            'expected_total' => ['required', 'integer', 'min:1'],
            'signature' => ['nullable', 'string', 'max:40'],
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], ['paid_on' => 'تاريخ الصرف', 'notes' => 'الملاحظة']);

        $batch = $this->service->pay($this->ids($request), (int) $data['expected_count'], (int) $data['expected_total'], $data['signature'] ?? null, $data['paid_on'], $data['notes'] ?? null, $request->user());

        return response()->json([
            'id' => $batch->id,
            'count' => $batch->cases_count,
            'total' => $batch->total,
            'url' => route('disbursements.show', $batch->id),
        ]);
    }

    public function index(Request $request)
    {
        $this->authorizePayer($request);

        $request->validate(['from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'q' => ['nullable', 'string', 'max:100']]);
        $query = Disbursement::query()
            ->when($request->filled('from'), fn ($q) => $q->whereDate('paid_on', '>=', $request->input('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('paid_on', '<=', $request->input('to')))
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = trim((string) $request->input('q'));
                $like = '%'.addcslashes($term, '%_\\').'%';
                $q->where(fn ($w) => $w->where('notes', 'like', $like)->orWhere('user_name', 'like', $like)->orWhere('id', ctype_digit($term) ? (int) $term : 0));
            });

        return view('dashboard.disbursements.index', [
            'batches' => (clone $query)->orderByDesc('paid_on')->orderByDesc('id')->paginate(25)->withQueryString(),
            'stats' => ['batches' => (clone $query)->count(), 'cases' => (int) (clone $query)->sum('cases_count'), 'total' => (int) (clone $query)->sum('total')],
        ]);
    }

    /** تعديل بيانات الدفعة (التاريخ والملاحظة)؛ حالاتها ومبالغها لا تتغير إلا بإلغاء الدفعة وتسجيلها من جديد. */
    public function edit(Request $request, Disbursement $disbursement)
    {
        $this->authorizePayer($request);

        return view('dashboard.disbursements.edit', ['disbursement' => $disbursement]);
    }

    public function update(Request $request, Disbursement $disbursement)
    {
        $this->authorizePayer($request);
        $data = $request->validate([
            'paid_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [], ['paid_on' => 'تاريخ الصرف', 'notes' => 'الملاحظة']);

        $old = $disbursement->paid_on->format('Y-m-d');
        $disbursement->update(['paid_on' => $data['paid_on'], 'notes' => blank($data['notes'] ?? null) ? null : trim($data['notes'])]);
        \App\Models\Logs::create([
            'type' => 'update',
            'message' => 'تعديل دفعة صرف رقم '.$disbursement->id.' (التاريخ من '.$old.' إلى '.$data['paid_on'].')',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);

        return redirect()->route('disbursements.show', $disbursement->id)->with('success', 'تم تعديل بيانات الدفعة');
    }

    public function show(Request $request, Disbursement $disbursement)
    {
        $this->authorizePayer($request);

        return view('dashboard.disbursements.show', $this->sheet($disbursement));
    }

    /** كشف الدفعة PDF. */
    public function print(Request $request, Disbursement $disbursement)
    {
        $this->authorizePayer($request);

        return PDF::loadView('dashboard.disbursements.print', $this->sheet($disbursement), [], [
            'mode' => 'utf-8',
            'format' => 'A4',
            'default_font_size' => 12,
            'default_font' => 'Arial',
        ])->stream();
    }

    public function destroy(Request $request, Disbursement $disbursement)
    {
        $this->authorizePayer($request);
        $this->service->cancel($disbursement, $request->user());

        return redirect()->route('disbursements.index')->with('success', 'تم إلغاء دفعة الصرف رقم '.$disbursement->id);
    }

    private function authorizePayer(Request $request): void
    {
        abort_unless(DisbursementService::userMayDisburse($request->user()), 403);
    }

    /** أرقام الحالات نص مفصول بفواصل: مصفوفة من آلاف العناصر يقطعها max_input_vars بصمت. */
    private function ids(Request $request): array
    {
        $ids = $request->input('ids');

        return is_string($ids) ? array_values(array_unique(array_filter(array_map('intval', explode(',', $ids))))) : [];
    }

    /**
     * حالات أرقام الهويات الملصقة.
     *
     * @return array{0: Collection, 1: Collection, 2: array<int, string>} الحالات، والمغلقة المحجوبة عن المستخدم (بلا بيانات)، وما لم يوجد
     */
    private function byPatientIds(Request $request, bool $seesClosed): array
    {
        $text = (string) $request->validate(['patients' => ['required', 'string', 'max:100000']], [], ['patients' => 'أرقام الهويات'])['patients'];
        $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9']);
        // أقل من 7 خانات ليس رقم هوية (ترقيم أو مبلغ في الكشف الملصق)
        $numbers = collect(preg_split('/[^0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY))
            ->filter(fn (string $number) => strlen($number) >= 7)
            ->uniqueStrict()->take(self::MAX_PASTED)->values();
        abort_if($numbers->isEmpty(), 422, 'لا توجد أرقام هويات في النص الملصق.');
        // Excel يسقط الصفر في أول الرقم
        $variants = fn (string $number) => array_unique([$number, str_pad($number, 9, '0', STR_PAD_LEFT), ltrim($number, '0')]);

        $records = Record::query()
            ->whereIn('records.patient_ID', $numbers->flatMap($variants)->uniqueStrict()->values()->all())
            ->orderBy('records.date')->orderBy('records.id')->get();
        $found = $records->map(fn (Record $record) => trim($record->patient_ID))->flip();
        $notFound = $numbers->filter(fn (string $number) => ! collect($variants($number))->contains(fn (string $variant) => $found->has($variant)))->values()->all();

        $hiddenClosed = collect();
        if (! $seesClosed) {
            [$closed, $records] = $records->partition(fn (Record $record) => $record->isArchived());
            $hiddenClosed = $closed->map(fn (Record $record) => ['id' => null, 'name' => null, 'patient_ID' => $record->patient_ID, 'doctor' => null, 'amount' => null, 'date' => null, 'reason' => DisbursementService::REASON_CLOSED])->values();
        }

        return [$records->values(), $hiddenClosed, $notFound];
    }

    /** بيانات حالة للملخص، بقيود ملف أعمدة المستخدم. */
    private function caseRow(Record $record): array
    {
        return [
            'id' => $record->id,
            'name' => $record->name,
            'patient_ID' => $this->columnAllowed('patient_ID') ? $record->patient_ID : null,
            'doctor' => $this->columnAllowed('doctor') ? $record->doctor : null,
            'amount' => (int) $record->doctor_share,
            'date' => $this->columnAllowed('date') ? substr((string) $record->date, 0, 10) : null,
        ];
    }

    /** بيانات صفحة الدفعة وكشفها: الحالات مجمعة حسب الطبيب (ضمن أعمدة المستخدم). */
    private function sheet(Disbursement $disbursement): array
    {
        $records = $disbursement->records()->orderBy('records.doctor')->orderBy('records.name')->get();
        $rows = $this->stripRows($records->map->toArray());
        $lookup = Doctor::lookup();
        $name = fn (array $row) => Doctor::cleanName(Doctor::canonicalName($row['doctor'] ?? null, $lookup)) ?: 'بدون طبيب';

        $byDoctor = $rows->groupBy(fn (array $row) => Doctor::normalize($name($row)))
            ->map(fn (Collection $group) => ['doctor' => $name($group->first()), 'count' => $group->count(), 'total' => (int) $group->sum('paid_amount')])
            ->sortByDesc('total')->values();

        return [
            'disbursement' => $disbursement,
            'summary' => $byDoctor,
            'groups' => $rows->groupBy(fn (array $row) => Doctor::normalize($name($row)))
                ->mapWithKeys(fn (Collection $group) => [$name($group->first()) => $group]),
        ];
    }
}
