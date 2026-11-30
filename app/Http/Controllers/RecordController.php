<?php

namespace App\Http\Controllers;

use App\Exports\RecordsExport;
use App\Imports\RecordsImport;
use App\Models\ColumnProfile;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Yajra\DataTables\Facades\DataTables;

class RecordController extends Controller
{
    use AuthorizesRequests;

    /** الحقول التي تقبلها الإضافة والتعديل من الطلب (حقول الإدارة والمكتب لها مساراتها وصلاحياتها). */
    private const RECORD_FIELDS = ['done', 'date', 'name', 'financier_number', 'age', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'amount', 'doctor_share', 'anesthesia', 'anesthesiologists_share', 'bed', 'private', 'notes', 'notes_2', 'address', 'displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id'];

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request)
    {
        $this->authorize('view', Record::class);
        if($request->ajax()) {
            // جلب بيانات المستخدمين من الجدول
            $records = $this->filteredRecordsQuery($request, 0);
            // التصفية بناءً على التواريخ
            if ($request->from_date != null && $request->to_date != null && $this->columnAllowed('date')) {
                $records->whereBetween('date', [$request->from_date, $request->to_date]);
            }

            if ($request->from_age != null && $request->to_age != null && $this->columnAllowed('age')) {
                $records->whereBetween('age', [$request->from_age, $request->to_age]);
            }

            if(false && $request->fieldNull != null) {
                $records->whereNull($request->fieldNull);
            }

            return $this->restrictDataTable(DataTables::of($records)
                    ->addIndexColumn()  // إضافة عمود الترقيم التلقائي
                    ->addColumn('financier', fn ($record) => $record->financier_name)
                    ->addColumn('displacement_status_label', fn ($record) => $record->displacement_status_label)
                    ->addColumn('income_status_label', fn ($record) => $record->income_status_label)
                    ->addColumn('family_burden_label', fn ($record) => $record->family_burden_label)
                    ->addColumn('distributed_label', fn ($record) => $record->distributed_label)
                    ->addColumn('branch_name', fn ($record) => $record->branch_name_sql)
                    ->addColumn('eligible_label', fn ($record) => $record->eligible_label)
                    ->addColumn('management_status_label', fn ($record) => $record->management_status_label)
                    ->addColumn('management_notes', fn ($record) => $record->management_notes)
                    ->addColumn('edit', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('archived', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('delete', function ($record) {
                        return $record->id;
                    })
                    ->with($this->dataTableMeta($request, 0)))
                    ->make(true);
        }

        $names = Record::select('name')->distinct()->pluck('name')->toArray();
        $pat_ids = Record::select('patient_ID')->distinct()->pluck('patient_ID')->toArray();
        $financiers = Record::select('financier_number')->distinct()->pluck('financier_number')->toArray();
        $operations = Record::select('operation')->distinct()->pluck('operation')->toArray();
        $doctors = Record::select('doctor')->distinct()->pluck('doctor')->toArray();
        $anesthesias = Record::select('anesthesia')->distinct()->pluck('anesthesia')->toArray();
        $user_names = Record::select('user_name')->distinct()->pluck('user_name')->toArray();
        $years = $this->recordYears(0);
        return view('dashboard.records.index', compact('names','pat_ids', 'financiers', 'operations', 'doctors', 'anesthesias', 'user_names', 'years'));
    }

    public function archivedRow(Request $request){
        $this->authorize('archived', Record::class);
        $this->denyBranchUser($request);
        if($request->ajax()) {
            $record = Record::findOrFail($request->id);
            $type = $request->type;
            if($type == 'restore') {
                $record->archived = 0;
            }
            if($type == 'archived') {
                $record->archived = 1;
            }
            $record->save();
            return response()->json($record->only(['id', 'archived']));
        }
    }
    public function archived(Request $request)
    {
        $this->authorize('view', Record::class);
        $this->authorizeArchive(1);
        if($request->ajax()) {
            // جلب بيانات المستخدمين من الجدول
            $records = $this->filteredRecordsQuery($request, 1);
            // التصفية بناءً على التواريخ
            if ($request->from_date != null && $request->to_date != null && $this->columnAllowed('date')) {
                $records->whereBetween('date', [$request->from_date, $request->to_date]);
            }

            if ($request->from_age != null && $request->to_age != null && $this->columnAllowed('age')) {
                $records->whereBetween('age', [$request->from_age, $request->to_age]);
            }

            if(false && $request->fieldNull != null) {
                $records->whereNull($request->fieldNull);
            }

            return $this->restrictDataTable(DataTables::of($records)
                    ->addIndexColumn()  // إضافة عمود الترقيم التلقائي
                    ->addColumn('financier', fn ($record) => $record->financier_name)
                    ->addColumn('displacement_status_label', fn ($record) => $record->displacement_status_label)
                    ->addColumn('income_status_label', fn ($record) => $record->income_status_label)
                    ->addColumn('family_burden_label', fn ($record) => $record->family_burden_label)
                    ->addColumn('distributed_label', fn ($record) => $record->distributed_label)
                    ->addColumn('branch_name', fn ($record) => $record->branch_name_sql)
                    ->addColumn('eligible_label', fn ($record) => $record->eligible_label)
                    ->addColumn('management_status_label', fn ($record) => $record->management_status_label)
                    ->addColumn('management_notes', fn ($record) => $record->management_notes)
                    ->addColumn('edit', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('archived', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('delete', function ($record) {
                        return $record->id;
                    })
                    ->with($this->dataTableMeta($request, 1)))
                    ->make(true);
        }

        $names = Record::select('name')->distinct()->pluck('name')->toArray();
        $pat_ids = Record::select('patient_ID')->distinct()->pluck('patient_ID')->toArray();
        $financiers = Record::select('financier_number')->distinct()->pluck('financier_number')->toArray();
        $operations = Record::select('operation')->distinct()->pluck('operation')->toArray();
        $doctors = Record::select('doctor')->distinct()->pluck('doctor')->toArray();
        $anesthesias = Record::select('anesthesia')->distinct()->pluck('anesthesia')->toArray();
        $user_names = Record::select('user_name')->distinct()->pluck('user_name')->toArray();
        $years = $this->recordYears(1);
        return view('dashboard.records.archived', compact('names','pat_ids', 'financiers', 'operations', 'doctors', 'anesthesias', 'user_names', 'years'));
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
        $request->validate($this->recordRules($fields));

        $data = $request->only($fields);
        $data['done'] = empty($data['done']) ? 0 : 1;
        // بلا صلاحية «تاريخ السجل» (أو بدون عمود التاريخ): تاريخ اليوم
        if (! in_array('date', $fields, true)) {
            $data['date'] = Carbon::now()->format('Y-m-d');
        }
        Record::create($data + [
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
        if($request->ajax()) {
            return response()->json(['message' => 'تم الإضافة بنجاح']);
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
            return response()->json($record->only(array_diff(array_unique($keys), $this->deniedFinancialFields())));
        }
        if($request->ajax()) {
            $record->user = $record->user;
            return response()->json($record->makeHidden($this->deniedFinancialFields()));
        }
        $financier_numbers = Record::select('financier_number')->distinct()->pluck('financier_number')->toArray();
        $operations = Record::select('operation')->distinct()->pluck('operation')->toArray();
        $doctors = Record::select('doctor')->distinct()->pluck('doctor')->toArray();
        $anesthesias = Record::select('anesthesia')->distinct()->pluck('anesthesia')->toArray();
        return view('dashboard.records.edit', compact('record', 'financier_numbers', 'operations', 'doctors', 'anesthesias'));
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, Record $record)
    {
        $this->authorize('update', Record::class);

        // يوزر الفرع: يعدّل "يستحق" وملاحظات الفرع فقط، وأي حقل آخر يُتجاهل
        if ($request->user()->isBranchUser()) {
            $data = $request->validate([
                'eligible' => ['nullable', 'boolean'],
                'branch_notes' => ['nullable', 'string', 'max:2000'],
            ]);
            if ($request->exists('eligible')) {
                $data['eligible'] = $request->input('eligible') === '' ? null : $request->input('eligible');
            }
            $record->update($data + $this->managementFields($request));
            return $request->ajax()
                ? response()->json(['message' => 'تم التحديث بنجاح'])
                : redirect()->route('records.index')->with('success', 'تم تعديل بيانات المريض');
        }

        // يُكتب فقط ما أُرسل ومسموح للمستخدم تعديله؛ ما عداه يبقى كما هو
        $this->normalizeSocialFields($request);
        $fields = $this->writableFields($request);
        $request->validate($this->recordRules($fields));

        $data = $request->only($fields);
        if (array_key_exists('done', $data)) {
            $data['done'] = $data['done'] ? 1 : 0;
        }
        $record->update($data + $this->managementFields($request));
        if($request->ajax()) {
            return response()->json(['message' => 'تم التحديث بنجاح']);
        }
        return redirect()->route('records.index')->with('success', 'تم تعديل بيانات المريض');
    }

    /**
     * تحديث حالة موافقة الإدارة وملاحظاتها (الطريقة الوحيدة لتعديل هذين الحقلين).
     */
    public function management(Request $request, Record $record)
    {
        $this->authorize('management', Record::class);
        if ($request->input('management_status') === '') {
            $request->merge(['management_status' => null]);
        }
        // validate يرجع الحقول المرسلة فقط: غير المرسل لا يُمسح
        $record->update($request->validate([
            'management_status' => ['nullable', Rule::in(array_keys(Record::MANAGEMENT_STATUSES))],
            'management_notes' => ['nullable', 'string', 'max:2000'],
        ]));
        return response()->json([
            'status' => $record->management_status,
            'status_label' => $record->management_status_label,
            'notes' => $record->management_notes,
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, $id)
    {
        $this->authorize('delete', Record::class);
        $this->denyBranchUser($request);
        $record = Record::findOrFail($id);
        $record->delete();
        if($request->ajax()) {
            return response()->json(['message' => 'تم حذف المريض بنجاح']);
        }
        return redirect()->back()->with('success', 'تم حذف المريض بنجاح');
    }


    public function import(Request $request)
    {
        $this->authorize('import', Record::class);
        $this->denyBranchUser($request);
        $file = $request->file('file');
        if (!$file) {
            return redirect()->back()->with('error', 'Please select a file to upload.');
        }
        Excel::import(new RecordsImport(
            canFinancial: $request->user()->can('financial', Record::class),
            canManage: $request->user()->can('management', Record::class),
        ), $file);

        return redirect()->route('records.index')->with('success', 'تم رفع ملف الإكسيل بنجاح');
    }
    public function export(Request $request)
    {
        $this->authorize('exportexcel', Record::class);
        $this->authorizeArchive((int) $request->input('archived', 0));
        $data = $request->filled('filters')
            ? $this->recordRows($this->filteredRecordsQuery($this->filtersRequest($request), (int) $request->input('archived', 0))->get())->all()
            : json_decode($request->data, true);
        // تحويل البيانات إلى collect (مع تفريغ الأعمدة غير المسموحة لملف الأعمدة المقيّد)
        $collection = $this->stripRows(collect($data));
        return Excel::download(new RecordsExport($collection, (bool) auth()->user()->can('financial', Record::class) && (is_null($allowedCols = auth()->user()->allowedRecordColumns()) || in_array('amount', $allowedCols, true))), 'سجلات المرضى ' . Carbon::now()->format('Y-m-d H:i:s') . '.xlsx');
    }

    public function print(Request $request)
    {
        $this->authorize('export', Record::class);
        $this->authorizeArchive((int) $request->input('archived', 0));
        if ($request->report == 'mali') {
            $this->authorize('financial', Record::class);
        }
        $records =$request->filled('filters')
            ? $this->recordRows($this->filteredRecordsQuery($this->filtersRequest($request), (int) $request->input('archived', 0))->get())->all()
            : json_decode($request->data, true); // 'true' لتحويلها إلى مصفوفة
        $records = $this->stripRows(collect($records))->all();
        $recordsCollection = collect($records); // تحويل المصفوفة إلى Collection
        $financiers_numbers = $recordsCollection->pluck('financier_number')->unique()->toArray();
        $financiers = Financier::whereIn('financier_number', $financiers_numbers)->pluck('name')->toArray();
        Logs::create([
            'type' => 'print',
            'message' => 'تم طباعة تقرير : ' . $request->report,
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
        // دوال الموجوع اخر سطر في التقرير
        $recordsTotal = collect($records)->map(function ($record){
            return [
                "amount" => $record['amount'] ?? '0',
                "doctor_share" => $record['doctor_share'] ?? '0',
                "anesthesiologists_share" => $record['anesthesiologists_share'] ?? '0',
                "bed" => $record['bed'] ?? '0',
                "private" => $record['private'] ?? '0',
            ];
        });
        $recordsTotalArray = [
            'amount' => collect($recordsTotal->pluck('amount')->toArray())->sum(),
            'doctor_share' => collect($recordsTotal->pluck('doctor_share')->toArray())->sum(),
            'anesthesiologists_share' => collect($recordsTotal->pluck('anesthesiologists_share')->toArray())->sum(),
            'bed' => collect($recordsTotal->pluck('bed')->toArray())->sum(),
            'private' => collect($recordsTotal->pluck('private')->toArray())->sum(),
        ];

        if($request->report == 'basic'){
            $pdf = PDF::loadView('dashboard.reports.basic',['records' =>  $recordsCollection,'recordsTotalArray' => $recordsTotalArray,'financiers' => $financiers],[],[
                'mode' => 'utf-8',
                'format' => 'A4-L',
                'default_font_size' => 12,
                'default_font' => 'Arial',
            ]);
            return $pdf->stream();
        }
        if($request->report == 'mali'){
            $pdf = PDF::loadView('dashboard.reports.mali',['records' =>  $recordsCollection,'recordsTotalArray' => $recordsTotalArray],[],[
                'mode' => 'utf-8',
                'format' => 'A4-L',
                'default_font_size' => 12,
                'default_font' => 'Arial',
            ]);
            return $pdf->stream();
        }
    }

    public function filterOptions(Request $request)
    {
        $this->authorize('view', Record::class);
        $this->authorizeArchive((int) $request->boolean('archived'));
        $column = $request->string('column')->toString();
        if (! array_key_exists($column, $this->filterableColumns()) || ! $this->columnAllowed($column)) {
            return response()->json(['values' => [], 'truncated' => false]);
        }

        // الأعمدة المالية يحجبها columnAllowed، وقائمة قيم التكلفة تبقى لأصحاب الصلاحية المالية فقط
        if ($column === 'amount' && ! auth()->user()->can('financial', Record::class)) {
            return response()->json(['values' => [], 'truncated' => false]);
        }

        $limit = min(max((int) $request->input('limit', 5000), 1), 5000);
        $expr = $this->columnExpression($column);
        $query = Record::query()
            ->leftJoin('financiers', 'financiers.financier_number', '=', 'records.financier_number')
            ->leftJoin('branches', 'branches.id', '=', 'records.branch_id')
            ->where('records.archived', (int) $request->boolean('archived'));
        if ($request->filled('year') && $request->input('year') !== 'all') {
            $query->whereYear('records.date', (int) $request->input('year'));
        }
        if ($request->filled('from_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '>=', $request->input('from_date'));
        if ($request->filled('to_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '<=', $request->input('to_date'));
        if ($request->filled('from_age') && $this->columnAllowed('age')) $query->where('records.age', '>=', (int) $request->input('from_age'));
        if ($request->filled('to_age') && $this->columnAllowed('age')) $query->where('records.age', '<=', (int) $request->input('to_age'));
        $this->applyColumnFilters($query, $request->input('filters', []));
        $query->whereNotNull($expr)->where($expr, '<>', '');
        if ($request->filled('q')) {
            $query->where($expr, 'like', '%'.$this->escapeLike($request->input('q')).'%');
        }
        $values = $query->distinct()->orderBy($expr)->limit($limit + 1)->pluck($expr);
        return response()->json(['values' => $values->take($limit)->values(), 'truncated' => $values->count() > $limit]);
    }

    private function columnExpression(string $column): string
    {
        return match ($column) {
            'financier' => 'financiers.name',
            'branch_name' => 'branches.name',
            default => 'records.'.$column,
        };
    }

    private function filteredRecordsQuery(Request $request, int $archived): Builder
    {
        $query = Record::query()
            ->leftJoin('financiers', 'financiers.financier_number', '=', 'records.financier_number')
            ->leftJoin('branches', 'branches.id', '=', 'records.branch_id')
            ->select('records.*', 'financiers.name as financier_name', 'branches.name as branch_name_sql')
            ->where('records.archived', $archived);

        $this->applyRecordFilters($query, $request);
        return $query->orderBy('records.date')->orderBy('records.id');
    }

    private function applyRecordFilters(Builder $query, Request $request): void
    {
        if ($request->filled('year') && $request->input('year') !== 'all') {
            $query->whereYear('records.date', (int) $request->input('year'));
        }
        if ($request->filled('from_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '>=', $request->input('from_date'));
        if ($request->filled('to_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '<=', $request->input('to_date'));
        if ($request->filled('from_age') && $this->columnAllowed('age')) $query->where('records.age', '>=', (int) $request->input('from_age'));
        if ($request->filled('to_age') && $this->columnAllowed('age')) $query->where('records.age', '<=', (int) $request->input('to_age'));
        if ($request->filled('q')) {
            $like = '%'.$this->escapeLike($request->input('q')).'%';
            $query->where(function (Builder $q) use ($like) {
                foreach (['name', 'patient_ID', 'phone_number1', 'phone_number2', 'operation', 'doctor', 'anesthesia', 'financier_number', 'address', 'displacement_address', 'notes'] as $column) {
                    if (! $this->columnAllowed($column)) continue;
                    $q->orWhere('records.'.$column, 'like', $like);
                }
            });
        }
        $this->applyColumnFilters($query, $request->input('filters', []));
    }

    /** مثل Excel: القيم المختارة داخل العمود الواحد تُضم بـ OR، وبين الأعمدة المختلفة كلها AND. */
    private function applyColumnFilters(Builder $query, mixed $filters): void
    {
        if (is_string($filters)) $filters = json_decode($filters, true) ?: [];
        foreach ((array) $filters as $column => $value) {
            $types = $this->filterableColumns();
            if (! isset($types[$column]) || ! $this->columnAllowed($column)) continue;
            $qualified = $this->columnExpression($column);
            $filter = is_array($value) ? $value : ['values' => [$value]];
            // Enum/boolean UI filters use a scalar `value`; list filters use `values`.
            $values = $filter['values'] ?? (array_key_exists('value', $filter) ? [$filter['value']] : $filter);
            $values = array_values(array_filter((array) $values, fn ($item) => $item !== '' && $item !== null));
            $empty = filter_var($filter['empty'] ?? false, FILTER_VALIDATE_BOOLEAN);
            // «أي قيمة غير فارغة» (بديل تحديد كل الخيارات) بدون إرسال كل النصوص
            $nonEmpty = $types[$column] === 'list' && filter_var($filter['nonempty'] ?? false, FILTER_VALIDATE_BOOLEAN);
            // «يحتوي على» (مثل Excel: نص البحث بدل اختيار القيم واحدة واحدة) — لأعمدة النص فقط
            $contains = $types[$column] === 'list' ? trim((string) ($filter['contains'] ?? '')) : '';
            if ($types[$column] === 'boolean') {
                $values = array_values(array_intersect(array_map('strval', $values), ['0', '1']));
            } elseif ($types[$column] === 'displacement_status') {
                $values = array_values(array_intersect($values, array_keys(Record::DISPLACEMENT_STATUSES)));
            } elseif ($types[$column] === 'management_status') {
                $values = array_values(array_intersect($values, array_keys(Record::MANAGEMENT_STATUSES)));
            } elseif ($types[$column] === 'income_status') {
                $values = array_values(array_intersect($values, array_keys(Record::INCOME_STATUSES)));
            } elseif ($types[$column] === 'family_burden') {
                $values = array_values(array_intersect($values, array_keys(Record::FAMILY_BURDENS)));
            }
            if (! $values && $contains === '' && ! $empty && ! $nonEmpty) continue;
            // القيم المحددة أو «يحتوي على» أو «فارغ» تُدمج بـ OR داخل العمود الواحد، وبين الأعمدة AND
            $isBoolean = $types[$column] === 'boolean';
            $condition = function (Builder $q) use ($qualified, $values, $contains, $empty, $isBoolean, $nonEmpty) {
                if ($nonEmpty) $q->orWhere(fn (Builder $e) => $e->whereNotNull($qualified)->where($qualified, '<>', ''));
                if ($values) $q->orWhereIn($qualified, $values);
                if ($contains !== '') $q->orWhere($qualified, 'like', '%'.$this->escapeLike($contains).'%');
                if ($empty) {
                    // العمود المنطقي: القيمة 0 ليست «فارغ»، فلا نقارنها بنص فارغ
                    $q->orWhere(function (Builder $e) use ($qualified, $isBoolean) {
                        $e->whereNull($qualified);
                        if (! $isBoolean) $e->orWhere($qualified, '');
                    });
                }
            };
            $query->where($condition);
        }
    }

    private function filterableColumns(): array
    {
        return ['name' => 'list', 'financier_number' => 'list', 'address' => 'list', 'displacement_address' => 'list', 'patient_ID' => 'list', 'operation' => 'list', 'doctor' => 'list', 'anesthesia' => 'list', 'user_name' => 'list', 'financier' => 'list', 'phone_number1' => 'list', 'phone_number2' => 'list', 'amount' => 'list', 'doctor_share' => 'list', 'anesthesiologists_share' => 'list', 'bed' => 'list', 'private' => 'list', 'notes' => 'list', 'notes_2' => 'list', 'branch_name' => 'list', 'branch_notes' => 'list', 'management_status' => 'management_status', 'management_notes' => 'list', 'displacement_status' => 'displacement_status', 'income_status' => 'income_status', 'family_burden' => 'family_burden', 'done' => 'boolean', 'distributed' => 'boolean', 'eligible' => 'boolean'];
    }

    private function dataTableMeta(Request $request, int $archived): array
    {
        $query = $this->filteredRecordsQuery($request, $archived);
        $meta = ['count' => (clone $query)->count(), 'totals' => []];
        if (auth()->user()->can('financial', Record::class)) {
            $totalsQuery = clone $query;
            $totalsQuery->reorder()->getQuery()->columns = null;
            $meta['totals'] = $totalsQuery->selectRaw('COALESCE(SUM(records.amount),0) amount, COALESCE(SUM(records.doctor_share),0) doctor_share, COALESCE(SUM(records.anesthesiologists_share),0) anesthesiologists_share, COALESCE(SUM(records.bed),0) bed, COALESCE(SUM(records.private),0) private')->first()->toArray();
        }
        $meta['totals'] = array_intersect_key($meta['totals'], array_flip(array_filter(array_keys($meta['totals']), fn ($key) => $this->columnAllowed($key))));
        return $meta;
    }

    /** null = بلا قيود؛ وإلا قائمة الأعمدة المسموحة لملف الأعمدة المقيّد (انظر User::allowedRecordColumns). */
    private function allowedColumns(): ?array
    {
        return auth()->user()?->allowedRecordColumns();
    }

    /** هل العمود (أو مفتاح الفلتر) مسموح للمستخدم الحالي؟ */
    private function columnAllowed(string $key): bool
    {
        if (in_array($key, $this->deniedFinancialFields(), true)) {
            return false;
        }
        $allowed = $this->allowedColumns();
        return $allowed === null || in_array(ColumnProfile::columnForFilter($key), $allowed, true);
    }

    /** الحقول المالية المحجوبة عن المستخدم الحالي (لا شيء لمن يملك records.financial). */
    private function deniedFinancialFields(): array
    {
        return auth()->user()->can('financial', Record::class) ? [] : Record::FINANCIAL_FIELDS;
    }

    /** أعمدة الجدول التي لا تُرسل قيمها للمستخدم الحالي (ملف أعمدة مقيّد أو بلا صلاحية مالية). */
    private function hiddenColumns(): array
    {
        return array_values(array_filter(array_keys(ColumnProfile::COLUMNS), fn (string $column) => ! $this->columnAllowed($column)));
    }

    /** إزالة قيم الأعمدة غير المسموحة من مخرجات DataTables (تبقى المفاتيح فارغة كي لا يشتكي JS). */
    private function restrictDataTable($table)
    {
        foreach ($this->hiddenColumns() as $column) {
            foreach (ColumnProfile::dataKeys($column) as $key) {
                $table->editColumn($key, fn () => null);
            }
        }
        // التصفية بفلاتر الصفحة فقط: بحث وترتيب DataTables القادمان من الطلب معطلان لأنهما يكشفان قيم الأعمدة المحجوبة
        return $table->whitelist([]);
    }

    private function stripRows(Collection $rows): Collection
    {
        $hidden = $this->hiddenColumns();
        if ($hidden === []) {
            return $rows;
        }
        $visible = array_values(array_diff(array_keys(ColumnProfile::COLUMNS), $hidden));
        return $rows->map(fn ($row) => ColumnProfile::stripRow((array) $row, $visible));
    }

    private function recordYears(int $archived): array
    {
        return Record::query()->where('archived', $archived)->whereNotNull('date')->selectRaw('DISTINCT YEAR(date) as year')->orderByDesc('year')->pluck('year')->all();
    }

    private function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function filtersRequest(Request $request): Request
    {
        $filters = json_decode($request->input('filters'), true) ?: [];
        return Request::create('/', 'GET', array_merge($request->only(['year', 'q', 'from_date', 'to_date', 'from_age', 'to_age']), ['filters' => $filters]));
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

    private function recordRows(Collection $records): Collection
    {
        return $records->values()->map(function (Record $record, int $index) {
            return array_merge($record->toArray(), ['DT_RowIndex' => $index + 1, 'financier' => $record->financier_name, 'branch_name' => $record->branch_name_sql, 'displacement_status_label' => $record->displacement_status_label, 'income_status_label' => $record->income_status_label, 'family_burden_label' => $record->family_burden_label, 'distributed_label' => $record->distributed_label, 'eligible_label' => $record->eligible_label, 'management_status_label' => $record->management_status_label]);
        });
    }

    private function socialFieldRules(): array
    {
        return [
            'displacement_status' => ['nullable', Rule::in(array_keys(Record::DISPLACEMENT_STATUSES))],
            'income_status' => ['nullable', Rule::in(array_keys(Record::INCOME_STATUSES))],
            'family_burden' => ['nullable', Rule::in(array_keys(Record::FAMILY_BURDENS))],
            'displacement_address' => ['nullable', 'string', 'max:255'],
            'distributed' => ['nullable', 'boolean'],
            'branch_id' => ['nullable', 'integer', 'exists:branches,id'],
        ];
    }

    /** الحقول التي يحق للمستخدم كتابتها: أعمدته المسموحة، والمالية و«تاريخ السجل» بصلاحيتيهما. */
    private function writableFields(Request $request): array
    {
        return array_values(array_filter(self::RECORD_FIELDS, fn (string $field) =>
            $this->columnAllowed($field === 'branch_id' ? 'branch_name' : $field)
            && ($field !== 'date' || $request->user()->can('date', Record::class))));
    }

    /** قواعد التحقق للحقول المسموحة فقط. */
    private function recordRules(array $fields): array
    {
        return array_intersect_key([
            'name' => 'required|string',
            'date' => 'required|date',
            'patient_ID' => 'required|integer',
            'age' => 'numeric|min:0|max:150',
            'phone_number1' => 'required',
            'operation' => 'required',
            'doctor' => 'required',
            'amount' => 'required',
            ...$this->socialFieldRules(),
        ], array_flip($fields));
    }

    /** أرشيف السجلات (صفحته وفلاتره وتصديره وطباعته) يحتاج records.archive. */
    private function authorizeArchive(int $archived): void
    {
        if ($archived !== 0) {
            $this->authorize('archive', Record::class);
        }
    }

    private function denyBranchUser(Request $request): void
    {
        abort_if($request->user()->isBranchUser(), 403);
    }

    private function normalizeSocialFields(Request $request): void
    {
        $request->merge(collect(['displacement_address', 'displacement_status', 'income_status', 'family_burden', 'distributed', 'branch_id'])
            ->filter(fn ($field) => $request->exists($field))
            ->mapWithKeys(fn ($field) => [$field => $request->input($field) === '' ? null : $request->input($field)])
            ->all());
    }
}
