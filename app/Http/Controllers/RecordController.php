<?php

namespace App\Http\Controllers;

use App\Exports\RecordsExport;
use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\ColumnProfile;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Services\RecordSearch;
use App\Services\RecordWorkflow;
use Carbon\Carbon;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Yajra\DataTables\Facades\DataTables;

/**
 * صفحات جدول السجلات: العرض، الأعداد، الفلاتر، المجاميع، التصدير، الطباعة، الحذف.
 * كل ما يُعرض أو يُصدّر محصور بالصفحة المفتوحة: مرحلة واحدة (محسوبة من الحقول، Record::stageSql) أو «الكل».
 */
class RecordController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** صفحة «جديد». */
    public function index(Request $request)
    {
        return $this->listing($request, Record::STAGE_NEW);
    }

    /** صفحة «الترشيح». */
    public function nomination(Request $request)
    {
        return $this->listing($request, Record::STAGE_NOMINATION);
    }

    /** صفحة «تم التنفيذ». */
    public function done(Request $request)
    {
        return $this->listing($request, Record::STAGE_DONE);
    }

    /** صفحة «مكتملة»: منفذة ومصروفة ومقبوضة. */
    public function completed(Request $request)
    {
        return $this->listing($request, Record::STAGE_COMPLETED);
    }

    /** صفحة «تم الرفض». */
    public function rejected(Request $request)
    {
        return $this->listing($request, Record::STAGE_REJECTED);
    }

    /** صفحة «مغلقة». */
    public function archived(Request $request)
    {
        return $this->listing($request, Record::STAGE_ARCHIVED);
    }

    /** صفحة «الكل»: كل المراحل معاً، والمغلقة لمن يملك صلاحيتها فقط. */
    public function all(Request $request)
    {
        return $this->listing($request, Record::PAGE_ALL);
    }

    /** أعداد الصفحات للتبويبات (بقيد الفرع، وبدون الأرشيف لمن لا يراه). */
    public function stageCounts()
    {
        $this->authorize('view', Record::class);

        return response()->json(['counts' => $this->visibleStageCounts()]);
    }

    private function listing(Request $request, string $stage)
    {
        $this->authorize('view', Record::class);
        $this->authorizeStage($stage);

        if ($request->ajax()) {
            $user = $request->user();
            // تغيير الممول من الجدول يمر من records.update: نفس شروطه
            $mayFinancier = ! $user->isBranchUser() && $user->can('update', Record::class) && $this->mayAssignFinancier();
            $mayArchive = $user->can('archive', Record::class);

            return $this->restrictDataTable(DataTables::of($this->filteredRecordsQuery($request, $stage))
                    ->addIndexColumn()  // إضافة عمود الترقيم التلقائي
                    ->addColumn('financier', fn ($record) => $record->financier_name)
                    ->addColumn('allocation', fn ($record) => $record->allocation_number ? $record->allocation_number.' · '.$record->allocation_year : null)
                    ->addColumn('displacement_status_label', fn ($record) => $record->displacement_status_label)
                    ->addColumn('income_status_label', fn ($record) => $record->income_status_label)
                    ->addColumn('family_burden_label', fn ($record) => $record->family_burden_label)
                    ->addColumn('distributed_label', fn ($record) => $record->distributed_label)
                    ->addColumn('branch_name', fn ($record) => $record->branch_name_sql)
                    ->addColumn('eligible_label', fn ($record) => $record->eligible_label)
                    ->addColumn('management_status_label', fn ($record) => $record->management_status_label)
                    ->addColumn('management_notes', fn ($record) => $record->management_notes)
                    ->addColumn('nomination_source_label', fn ($record) => $record->nomination_source_label)
                    // الإغلاق والقبض والصرف (closed_by_name من الاستعلام نفسه)
                    ->addColumn('closure_reason_label', fn ($record) => $record->closure_reason_label)
                    ->addColumn('closed_at_label', fn ($record) => $record->closed_at?->format('Y-m-d'))
                    ->addColumn('funded_label', fn ($record) => $this->fundedLabel($record))
                    ->addColumn('paid_label', fn ($record) => $this->paidLabel($record))
                    // ما يحق للمستخدم على الصف (أزرار «تمت» وقرار الإدارة) مع سبب المنع
                    ->addColumn('flags', fn ($record) => RecordWorkflow::rowFlags($record, $user))
                    ->addColumn('rejection', fn ($record) => $this->rejectionInfo($record))
                    ->addColumn('can_financier', fn ($record) => $mayFinancier && (! $record->isArchived() || $mayArchive))
                    // مفاتيح عمود الإقرار (null لمن لا يحق له)
                    ->addColumn('consent', fn ($record) => $record->consentRowData($user)['consent'])
                    ->addColumn('consent_url', fn ($record) => $record->consentRowData($user)['consent_url'])
                    ->addColumn('consent_upload_url', fn ($record) => $record->consentRowData($user)['consent_upload_url'])
                    ->addColumn('has_exit_file', fn ($record) => $record->consentRowData($user)['has_exit_file'])
                    ->addColumn('files_count', fn ($record) => $record->consentRowData($user)['files_count'])
                    ->addColumn('files_url', fn ($record) => $record->consentRowData($user)['files_url'])
                    ->addColumn('edit', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('archived', function ($record) {
                        return $record->id;
                    })
                    ->addColumn('delete', function ($record) {
                        return $record->id;
                    })
                    ->with($this->dataTableMeta($request, $stage)))
                    ->make(true);
        }

        // قوائم الاقتراحات في نافذة التعديل: للأعمدة المسموحة فقط
        $names = $this->suggestions('name');
        $pat_ids = $this->suggestions('patient_ID');
        $operations = $this->suggestions('operation');
        $doctors = $this->suggestions('doctor');
        $anesthesias = $this->suggestions('anesthesia');
        $user_names = $this->suggestions('user_name');
        $years = $this->recordYears($stage);
        $stageCounts = $this->visibleStageCounts();
        // صفحة «جديد» تبقى باسم index لأجزاء الميزات الأخرى (زر الإضافة والاستيراد)
        $page = $stage === Record::STAGE_NEW ? 'index' : $stage;

        return view('dashboard.records.index', compact('page', 'stage', 'stageCounts', 'names', 'pat_ids', 'operations', 'doctors', 'anesthesias', 'user_names', 'years'));
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, $id)
    {
        $this->authorize('delete', Record::class);
        $this->denyBranchUser($request);
        $record = Record::findOrFail($id);
        $this->authorizeArchive((int) $record->archived);
        $record->delete();
        if($request->ajax()) {
            return response()->json(['message' => 'تم حذف المريض بنجاح']);
        }
        return redirect()->back()->with('success', 'تم حذف المريض بنجاح');
    }

    public function export(Request $request)
    {
        $this->authorize('exportexcel', Record::class);
        $collection = $this->pageRows($request);
        return Excel::download(new RecordsExport($collection, (bool) auth()->user()->can('financial', Record::class) && (is_null($allowedCols = auth()->user()->allowedRecordColumns()) || in_array('amount', $allowedCols, true))), 'سجلات المرضى ' . Carbon::now()->format('Y-m-d H:i:s') . '.xlsx');
    }

    public function print(Request $request)
    {
        $this->authorize('export', Record::class);
        if ($request->report == 'mali') {
            $this->authorize('financial', Record::class);
        }
        $recordsCollection = $this->pageRows($request);
        $records = $recordsCollection->all();
        $financiers_numbers = $recordsCollection->pluck('financier_number')->unique()->toArray();
        $financiers = $this->columnAllowed('financier') ? Financier::whereIn('financier_number', $financiers_numbers)->pluck('name')->toArray() : [];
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
        $stage = $this->requestStage($request);
        $this->authorizeStage($stage);
        $column = $request->string('column')->toString();
        // أعمدة خياراتها ثابتة في الواجهة
        $static = [...Record::PAGE_ALL_COLUMNS, 'closure_reason', 'funded', 'paid'];
        if (! array_key_exists($column, $this->filterableColumns()) || in_array($column, $static, true) || ! $this->columnAllowed($column)) {
            return response()->json(['values' => [], 'truncated' => false]);
        }

        // الأعمدة المالية يحجبها columnAllowed، وقائمة قيم التكلفة تبقى لأصحاب الصلاحية المالية فقط
        if ($column === 'amount' && ! auth()->user()->can('financial', Record::class)) {
            return response()->json(['values' => [], 'truncated' => false]);
        }

        $limit = min(max((int) $request->input('limit', 5000), 1), 5000);
        $expr = $this->columnExpression($column);
        $query = $this->pageQuery($stage);
        // q هنا نص البحث داخل قيم العمود، وليس البحث العام
        $this->applyRecordFilters($query, $request, $stage, withTerm: false);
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
            'allocation' => 'financiers.allocation_number',
            'branch_name' => 'branches.name',
            'archive_state' => 'records.archived',
            default => 'records.'.$column,
        };
    }

    /** صفحة الأرشيف تحتاج records.archive، وباقي الصفحات يكفيها العرض. */
    private function authorizeStage(string $stage): void
    {
        $this->authorizeArchive($stage === Record::STAGE_ARCHIVED ? 1 : 0);
    }

    /** الصفحة المطلوبة من طلبات الفلاتر والتصدير والطباعة (stage، أو archived وحدها). */
    private function requestStage(Request $request): string
    {
        $stage = $request->input('stage');
        if ($stage === null || $stage === '') {
            return $request->boolean('archived') ? Record::STAGE_ARCHIVED : Record::STAGE_NEW;
        }
        abort_unless(is_string($stage) && array_key_exists($stage, Record::PAGE_LABELS), 422);

        return $stage;
    }

    /** صفوف التصدير والطباعة: صفحة واحدة بنفس فلاتر الجدول، من السيرفر فقط. */
    private function pageRows(Request $request): Collection
    {
        $stage = $this->requestStage($request);
        $this->authorizeStage($stage);
        $records = $this->filteredRecordsQuery($this->filtersRequest($request), $stage)->get();

        $rows = $this->recordRows($records);
        if ($stage === Record::PAGE_ALL) {
            $rows = $rows->map(fn (array $row, int $index) => $row + ['page_stage' => $records[$index]->stage_label]);
        }

        // تفريغ الأعمدة غير المسموحة لملف الأعمدة المقيّد
        return $this->dropLifecycleKeys($this->stripRows($rows), $stage);
    }

    /** أعمدة الإغلاق والصرف تُصدَّر حيث لها معنى ولمن تحق له فقط؛ وجود المفتاح هو ما يضيف العمود للملف. */
    private function dropLifecycleKeys(Collection $rows, string $stage): Collection
    {
        $closure = in_array($stage, [Record::STAGE_ARCHIVED, Record::PAGE_ALL], true) && auth()->user()->can('archive', Record::class);
        $payment = in_array($stage, [Record::STAGE_DONE, Record::STAGE_COMPLETED, Record::PAGE_ALL], true);
        $drop = [];
        foreach (['closure_reason_label' => 'closure_reason', 'closure_notes' => 'closure_notes', 'closed_by_name' => 'closed_by', 'closed_at_label' => 'closed_at'] as $key => $column) {
            if (! $closure || ! $this->columnAllowed($column)) {
                $drop[] = $key;
            }
        }
        foreach (['funded_label' => 'funded', 'paid_label' => 'paid', 'paid_amount' => 'paid_amount'] as $key => $column) {
            if (! $payment || ! $this->columnAllowed($column)) {
                $drop[] = $key;
            }
        }

        return $rows->map(fn (array $row) => array_diff_key($row, array_flip($drop)));
    }

    private function fundedLabel(Record $record): string
    {
        return $record->isFunded() ? 'نعم' : 'لا';
    }

    /** تاريخ دفعة الصرف (paid_on_sql من الاستعلام)، أو «لم يُصرف». */
    private function paidLabel(Record $record): string
    {
        if (! $record->isPaid()) {
            return 'لم يُصرف';
        }

        return $record->paid_on_sql ? Carbon::parse($record->paid_on_sql)->format('Y-m-d') : 'مصروف';
    }

    /** حصر الاستعلام بحالات الصفحة. */
    private function onPage(Builder $query, string $stage): Builder
    {
        if ($stage === Record::PAGE_ALL) {
            return $query->when(! auth()->user()->can('archive', Record::class), fn (Builder $q) => $q->where('records.archived', 0));
        }

        return $query->where('records.archived', $stage === Record::STAGE_ARCHIVED ? 1 : 0)->stage($stage);
    }

    /** سجلات صفحة واحدة مع جداولها المرتبطة، بقيد الفرع. */
    private function pageQuery(string $stage): Builder
    {
        return $this->onPage(Record::query()
            ->leftJoin('financiers', 'financiers.financier_number', '=', 'records.financier_number')
            ->leftJoin('branches', 'branches.id', '=', 'records.branch_id'), $stage);
    }

    private function filteredRecordsQuery(Request $request, string $stage): Builder
    {
        $query = $this->pageQuery($stage)
            ->select('records.*', 'financiers.name as financier_name', 'financiers.allocation_number as allocation_number', 'financiers.allocation_year as allocation_year', 'branches.name as branch_name_sql')
            // استعلامات فرعية لا ربط: لا تلتبس أسماء الأعمدة، ولا استعلام لكل صف
            ->selectRaw('(SELECT users.name FROM users WHERE users.id = records.closed_by) as closed_by_name')
            ->selectRaw('(SELECT disbursements.paid_on FROM disbursements WHERE disbursements.id = records.disbursement_id) as paid_on_sql');

        $this->applyRecordFilters($query, $request, $stage);
        return $query->orderBy('records.date')->orderBy('records.id');
    }

    /** حالات «تم التنفيذ» المطابقة لفلاتر الجدول الحالية (للصرف الجماعي)، بقيد الفرع وملف الأعمدة. */
    public function selectionQuery(Request $request): Builder
    {
        return $this->filteredRecordsQuery($this->filtersRequest($request), Record::STAGE_DONE);
    }

    private function applyRecordFilters(Builder $query, Request $request, string $stage, bool $withTerm = true): void
    {
        // شرائح الصرف تكشف حالة الصرف، فليست لمستخدم الفرع
        if (is_string($request->input('payment')) && ! auth()->user()->isBranchUser()) {
            $query->payment($request->input('payment'));
        }
        $year = $request->input('year');
        if ($request->filled('year') && ! in_array($year, ['all', Record::YEAR_RECENT], true)) {
            $query->whereYear('records.date', (int) $request->input('year'));
        }
        if ($request->filled('from_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '>=', $request->input('from_date'));
        if ($request->filled('to_date') && $this->columnAllowed('date')) $query->whereDate('records.date', '<=', $request->input('to_date'));
        if ($request->filled('from_age') && $this->columnAllowed('age')) $query->where('records.age', '>=', (int) $request->input('from_age'));
        if ($request->filled('to_age') && $this->columnAllowed('age')) $query->where('records.age', '<=', (int) $request->input('to_age'));
        if ($withTerm && $request->filled('q')) {
            RecordSearch::applyTerm($query, $request->input('q'), fn (string $column) => $this->columnAllowed($column));
        }
        // عرض حالة واحدة (القفز من نتائج البحث)، ضمن نفس الصفحة وقيود الفرع
        if ($request->filled('focus')) {
            $query->where('records.id', (int) $request->input('focus'));
        }
        $filtered = $this->applyColumnFilters($query, $request->input('filters', []));

        // حد العرض الافتراضي يسقط مع أي بحث مقصود: نص، حالة واحدة، فترة، أو فلتر عمود مطبق فعلاً.
        // (q في قوائم قيم الأعمدة هو البحث داخل القائمة، وهو بحث أيضاً)
        if ($year === Record::YEAR_RECENT && ! in_array($stage, Record::ALL_YEARS_STAGES, true) && ! in_array($request->input('payment'), ['unfunded', 'ready'], true) && ! $filtered && ! $request->filled('q') && ! $request->filled('focus') && ! $this->hasRange($request)) {
            $query->recent();
        }
    }

    /** فترة تاريخ أو عمر مطبقة (على عمود مسموح). */
    private function hasRange(Request $request): bool
    {
        foreach (['from_date' => 'date', 'to_date' => 'date', 'from_age' => 'age', 'to_age' => 'age'] as $input => $column) {
            if ($request->filled($input) && $this->columnAllowed($column)) {
                return true;
            }
        }

        return false;
    }

    /** مثل Excel: القيم المختارة داخل العمود الواحد تُضم بـ OR، وبين الأعمدة المختلفة كلها AND. */
    private function applyColumnFilters(Builder $query, mixed $filters): bool
    {
        $applied = false;
        if (is_string($filters)) $filters = json_decode($filters, true) ?: [];
        foreach ((array) $filters as $column => $value) {
            $types = $this->filterableColumns();
            if (! isset($types[$column]) || ! $this->columnAllowed($column)) continue;
            $qualified = $this->columnExpression($column);
            $filter = is_array($value) ? $value : ['values' => [$value]];
            // «الصفحة» ليست عموداً: تعبير المرحلة المحسوب
            if ($column === 'page_stage') {
                $stages = array_values(array_intersect(array_keys(Record::STAGES), (array) ($filter['values'] ?? $filter['value'] ?? [])));
                if ($stages) {
                    $query->whereIn(DB::raw(Record::stageSql()), $stages);
                    $applied = true;
                }
                continue;
            }
            // سبب الإغلاق للمغلقة فقط، و«غير محدد» ما أُغلق قبل إلزام السبب
            if ($column === 'closure_reason') {
                $reasons = array_keys(Record::CLOSURE_REASONS);
                $selected = array_map('strval', (array) ($filter['values'] ?? $filter['value'] ?? []));
                $known = array_values(array_intersect($selected, $reasons));
                $unknown = in_array('unknown', $selected, true);
                if ($known || $unknown) {
                    $query->where('records.archived', 1)->where(function (Builder $q) use ($known, $unknown, $reasons) {
                        if ($known) {
                            $q->orWhereIn('records.closure_reason', $known);
                        }
                        if ($unknown) {
                            $q->orWhereNull('records.closure_reason')->orWhereNotIn('records.closure_reason', $reasons);
                        }
                    });
                    $applied = true;
                }
                continue;
            }
            // القبض والصرف ليسا عمودين مخزنين بنعم/لا
            if ($column === 'funded' || $column === 'paid') {
                $selected = array_values(array_unique(array_intersect(array_map('strval', (array) ($filter['values'] ?? $filter['value'] ?? [])), ['0', '1'])));
                if (count($selected) === 1) {
                    $yes = $selected[0] === '1';
                    if ($column === 'funded') {
                        $query->whereRaw(($yes ? '' : 'NOT ').Record::fundedSql());
                    } elseif ($yes) {
                        $query->whereNotNull('records.disbursement_id');
                    } else {
                        $query->whereNull('records.disbursement_id');
                    }
                    $applied = true;
                }
                continue;
            }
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
            } elseif ($types[$column] === 'nomination_source') {
                $values = array_values(array_intersect($values, array_keys(Record::NOMINATION_SOURCES)));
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
            $applied = true;
        }

        return $applied;
    }

    private function filterableColumns(): array
    {
        $columns = ['name' => 'list', 'financier_number' => 'list', 'address' => 'list', 'displacement_address' => 'list', 'patient_ID' => 'list', 'operation' => 'list', 'doctor' => 'list', 'anesthesia' => 'list', 'user_name' => 'list', 'financier' => 'list', 'allocation' => 'list', 'phone_number1' => 'list', 'phone_number2' => 'list', 'amount' => 'list', 'doctor_share' => 'list', 'anesthesiologists_share' => 'list', 'bed' => 'list', 'private' => 'list', 'notes' => 'list', 'notes_2' => 'list', 'branch_name' => 'list', 'branch_notes' => 'list', 'management_status' => 'management_status', 'management_notes' => 'list', 'nomination_source' => 'nomination_source', 'displacement_status' => 'displacement_status', 'income_status' => 'income_status', 'family_burden' => 'family_burden', 'done' => 'boolean', 'distributed' => 'boolean', 'eligible' => 'boolean', 'page_stage' => 'stage', 'archive_state' => 'boolean', 'closure_reason' => 'closure_reason', 'funded' => 'boolean', 'paid' => 'boolean'];
        if (! Record::showsPrivate()) {
            unset($columns['private']);
        }

        return $columns;
    }

    /** المجاميع والعدد للصفحة الحالية بعد الفلاتر. */
    private function dataTableMeta(Request $request, string $stage): array
    {
        $query = $this->filteredRecordsQuery($request, $stage);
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

    /** من رفض الحالة وسببه (لصفحة «تم الرفض»)؛ السبب محجوب إن كان عموده محجوباً عن المستخدم. */
    private function rejectionInfo(Record $record): ?array
    {
        if ($record->stage !== Record::STAGE_REJECTED) {
            return null;
        }
        $byManagement = $record->managementDecision() === 'rejected';
        $allowed = $this->columnAllowed($byManagement ? 'management_status' : 'branch_notes');

        return [
            'by' => $byManagement ? 'الإدارة' : 'المكتب',
            'reason' => $allowed ? ($byManagement ? $record->management_notes : $record->branch_notes) : null,
            'hidden' => ! $allowed,
        ];
    }

    /** القيم المميزة لعمود (بقيد الفرع، ودون الأرشيف لمن لا يملك صلاحيته)، أو لا شيء إن كان العمود محجوباً. */
    private function suggestions(string $column): array
    {
        if (! $this->columnAllowed($column)) {
            return [];
        }

        return Record::query()
            ->when(! auth()->user()->can('archive', Record::class), fn (Builder $query) => $query->where('records.archived', 0))
            ->select($column)->distinct()->pluck($column)->toArray();
    }

    private function visibleStageCounts(): array
    {
        // بنفس حد العرض الافتراضي الذي يفتح به الجدول
        $counts = Record::stageCounts(Record::query()->recent());
        if (! auth()->user()->can('archive', Record::class)) {
            unset($counts[Record::STAGE_ARCHIVED]);
        }

        // «الكل» يطابق جدوله (بحد العرض)، ثم الصفحات التي تعرض كل السنوات بعددها الكامل
        $all = array_sum($counts);
        $full = Record::stageCounts();
        foreach (Record::ALL_YEARS_STAGES as $stage) {
            $counts[$stage] = $full[$stage];
        }

        return $counts + [Record::PAGE_ALL => $all];
    }

    private function recordYears(string $stage): array
    {
        return $this->onPage(Record::query(), $stage)->whereNotNull('date')->selectRaw('DISTINCT YEAR(date) as year')->orderByDesc('year')->pluck('year')->all();
    }

    private function filtersRequest(Request $request): Request
    {
        $filters = $request->input('filters', []);
        if (is_string($filters)) $filters = json_decode($filters, true);
        return Request::create('/', 'GET', array_merge($request->only(['year', 'q', 'from_date', 'to_date', 'from_age', 'to_age', 'focus', 'payment']), ['filters' => $filters ?: []]));
    }

    private function recordRows(Collection $records): Collection
    {
        $user = auth()->user();

        return $records->values()->map(function (Record $record, int $index) use ($user) {
            return array_merge($record->toArray(), ['DT_RowIndex' => $index + 1, 'financier' => $record->financier_name, 'allocation' => $record->allocation_number ? $record->allocation_number.' · '.$record->allocation_year : null, 'branch_name' => $record->branch_name_sql, 'displacement_status_label' => $record->displacement_status_label, 'income_status_label' => $record->income_status_label, 'family_burden_label' => $record->family_burden_label, 'distributed_label' => $record->distributed_label, 'eligible_label' => $record->eligible_label, 'management_status_label' => $record->management_status_label, 'nomination_source_label' => $record->nomination_source_label, 'closure_reason_label' => $record->closure_reason_label, 'closed_at_label' => $record->closed_at?->format('Y-m-d'), 'funded_label' => $this->fundedLabel($record), 'paid_label' => $this->paidLabel($record), 'consent' => $record->consentRowData($user)['consent']]);
        });
    }
}
