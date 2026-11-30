<?php

namespace App\Http\Controllers;

use App\Exports\RecordsExport;
use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\ColumnProfile;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Services\RecordSearch;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Yajra\DataTables\Facades\DataTables;

/** صفحات جدول السجلات: العرض، الفلاتر، المجاميع، التصدير، الطباعة، الحذف. */
class RecordController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** صفحة «السجلات» الحالية: كل غير المؤرشف. */
    public function index(Request $request)
    {
        $this->authorize('view', Record::class);

        return $this->listing($request, 0);
    }

    public function archived(Request $request)
    {
        $this->authorize('view', Record::class);
        $this->authorizeArchive(1);

        return $this->listing($request, 1);
    }

    /** صفحة «الترشيح»: لم تُنفذ بعد. */
    public function nomination()
    {
        abort(501);
    }

    /** صفحة «تم التنفيذ»: لم تُنفذ بعد. */
    public function done()
    {
        abort(501);
    }

    /** صفحة «تم الرفض»: لم تُنفذ بعد. */
    public function rejected()
    {
        abort(501);
    }

    /** أعداد الصفحات للتبويبات: لم تُنفذ بعد. */
    public function stageCounts()
    {
        abort(501);
    }

    private function listing(Request $request, int $archived)
    {
        if($request->ajax()) {
            // جلب بيانات المستخدمين من الجدول
            $records = $this->filteredRecordsQuery($request, $archived);
            // التصفية بناءً على التواريخ
            if ($request->from_date != null && $request->to_date != null && $this->columnAllowed('date')) {
                $records->whereBetween('date', [$request->from_date, $request->to_date]);
            }

            if ($request->from_age != null && $request->to_age != null && $this->columnAllowed('age')) {
                $records->whereBetween('age', [$request->from_age, $request->to_age]);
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
                    ->addColumn('nomination_source_label', fn ($record) => $record->nomination_source_label)
                    // مفاتيح عمود الإقرار (null لمن لا يحق له)
                    ->addColumn('consent', fn ($record) => $record->consentRowData(auth()->user())['consent'])
                    ->addColumn('consent_url', fn ($record) => $record->consentRowData(auth()->user())['consent_url'])
                    ->addColumn('consent_upload_url', fn ($record) => $record->consentRowData(auth()->user())['consent_upload_url'])
                    ->addColumn('edit', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('archived', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('delete', function ($record) {
                        return $record->id;
                    })
                    ->with($this->dataTableMeta($request, $archived)))
                    ->make(true);
        }

        // قوائم الاقتراحات في نافذة التعديل
        $names = Record::select('name')->distinct()->pluck('name')->toArray();
        $pat_ids = Record::select('patient_ID')->distinct()->pluck('patient_ID')->toArray();
        $financiers = Record::select('financier_number')->distinct()->pluck('financier_number')->toArray();
        $operations = Record::select('operation')->distinct()->pluck('operation')->toArray();
        $doctors = Record::select('doctor')->distinct()->pluck('doctor')->toArray();
        $anesthesias = Record::select('anesthesia')->distinct()->pluck('anesthesia')->toArray();
        $user_names = Record::select('user_name')->distinct()->pluck('user_name')->toArray();
        $years = $this->recordYears($archived);
        $page = $archived ? 'archived' : 'index';

        return view('dashboard.records.index', compact('page', 'names', 'pat_ids', 'financiers', 'operations', 'doctors', 'anesthesias', 'user_names', 'years'));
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
            RecordSearch::like($query, $column, $expr, $request->input('q'));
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
            RecordSearch::applyTerm($query, $request->input('q'), fn (string $column) => $this->columnAllowed($column));
        }
        // عرض حالة واحدة (القفز من نتائج البحث)، ضمن نفس الصفحة وقيود الفرع
        if ($request->filled('focus')) {
            $query->where('records.id', (int) $request->input('focus'));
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
            $condition = function (Builder $q) use ($column, $qualified, $values, $contains, $empty, $isBoolean, $nonEmpty) {
                if ($nonEmpty) $q->orWhere(fn (Builder $e) => $e->whereNotNull($qualified)->where($qualified, '<>', ''));
                if ($values) $q->orWhereIn($qualified, $values);
                if ($contains !== '') RecordSearch::like($q, $column, $qualified, $contains, 'or');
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

    private function recordYears(int $archived): array
    {
        return Record::query()->where('archived', $archived)->whereNotNull('date')->selectRaw('DISTINCT YEAR(date) as year')->orderByDesc('year')->pluck('year')->all();
    }

    private function filtersRequest(Request $request): Request
    {
        $filters = json_decode($request->input('filters'), true) ?: [];
        return Request::create('/', 'GET', array_merge($request->only(['year', 'q', 'from_date', 'to_date', 'from_age', 'to_age', 'focus']), ['filters' => $filters]));
    }

    private function recordRows(Collection $records): Collection
    {
        return $records->values()->map(function (Record $record, int $index) {
            return array_merge($record->toArray(), ['DT_RowIndex' => $index + 1, 'financier' => $record->financier_name, 'branch_name' => $record->branch_name_sql, 'displacement_status_label' => $record->displacement_status_label, 'income_status_label' => $record->income_status_label, 'family_burden_label' => $record->family_burden_label, 'distributed_label' => $record->distributed_label, 'eligible_label' => $record->eligible_label, 'management_status_label' => $record->management_status_label, 'nomination_source_label' => $record->nomination_source_label, 'consent' => $record->consentRowData(auth()->user())['consent']]);
        });
    }
}
