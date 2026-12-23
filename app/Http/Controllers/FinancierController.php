<?php

namespace App\Http\Controllers;

use App\Exports\FinanciersExport;
use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Financier;
use App\Models\FinancierNotice;
use App\Models\Logs;
use App\Models\Record;
use App\Services\AllocationClient;
use App\Support\ArabicText;
use App\Support\UploadedDocument;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use RuntimeException;
use Throwable;
use Yajra\DataTables\Facades\DataTables;

/** الممولين (خطة 2.7). لا يكتب أي شيء في جدول السجلات. */
class FinancierController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    private const ALLOCATION_KEY = '/\A\d{4}-\d{1,9}\z/';

    /** أعمدة التكلفة والمتبقي (مشتقة من تكلفة الحالات): لمن يرى أموال السجلات فقط، انظر showsCosts(). */
    private const COST_COLUMNS = [
        'cost_total' => ['COALESCE(case_counts.cost_total, 0)', 'number'],
        // ممول بلا مبلغ لا متبقي له (NULL)
        'remaining' => ['(financiers.amount_ils - COALESCE(case_counts.cost_total, 0))', 'number'],
    ];

    /** مفتاح الفلتر => [تعبير SQL، النوع text|number|bool|enum]. المفاتيح هي أسماء أعمدة الجدول. */
    private const FILTER_COLUMNS = [
        // تعبيره الفعلي هو الرقم كما يُعرض (filterColumns)
        'financier_number' => ['financiers.financier_number', 'text'],
        'name' => ['financiers.name', 'text'],
        'type' => ['financiers.type', 'enum'],
        'stage' => ['financiers.stage', 'text'],
        'maneger_name' => ['financiers.maneger_name', 'text'],
        'amount_ils' => ['financiers.amount_ils', 'number'],
        'number_cases' => ['financiers.number_cases', 'number'],
        'registered_cases' => ['COALESCE(case_counts.registered, 0)', 'number'],
        'done_cases' => ['COALESCE(case_counts.done_count, 0)', 'number'],
        'completion_project' => ['financiers.completion_project', 'bool'],
        'push_project' => ['financiers.push_project', 'bool'],
        'project_distribution' => ['financiers.project_distribution', 'bool'],
        'project_archive' => ['financiers.project_archive', 'bool'],
    ];

    /** الجدول (تبويب الحاليين أو الأرشيف)، وبياناته عند طلب AJAX. */
    public function index(Request $request)
    {
        $this->authorize('view', Financier::class);
        $archived = $this->archivedFlag($request);
        $costs = $this->showsCosts();

        if ($request->ajax()) {
            // البحث والترتيب من filteredQuery وحدها (الجدول لا يرسل هذه)؛ طلب مصنوع بها قد يستنتج قيمة عمود محجوب
            $request->merge(['columns' => [], 'search' => [], 'order' => []]);
            $query = $this->filteredQuery($request, $archived);

            $table = DataTables::of($query);
            $noticeCounts = FinancierNotice::query()->selectRaw('financier_id, COUNT(*) AS total')->groupBy('financier_id')->pluck('total', 'financier_id');
            if ($costs) {
                $table->editColumn('cost_total', fn (Financier $financier) => (float) $financier->cost_total)
                    ->editColumn('remaining', fn (Financier $financier) => $financier->remaining === null ? null : (float) $financier->remaining);
            }

            return $table
                ->addIndexColumn()
                ->addColumn('number_short', fn (Financier $financier) => Financier::numberParts($financier->financier_number)['number'])
                ->addColumn('number_year', fn (Financier $financier) => Financier::numberParts($financier->financier_number)['year'])
                ->editColumn('registered_cases', fn (Financier $financier) => (int) $financier->registered_cases)
                ->editColumn('done_cases', fn (Financier $financier) => (int) $financier->done_cases)
                ->addColumn('incomplete', fn (Financier $financier) => $financier->isIncomplete())
                ->addColumn('edit', fn (Financier $financier) => $financier->id)
                ->addColumn('notices_count', fn (Financier $financier) => $noticeCounts[$financier->id] ?? 0)
                ->addColumn('receipt_url', fn (Financier $financier) => $financier->hasReceipt() ? route('financiers.receipt', $financier->id) : null)
                ->addColumn('attachment_url', fn (Financier $financier) => $financier->hasAttachment() ? route('financiers.attachment', $financier->id) : null)
                ->with($this->totals($query))
                ->make(true);
        }

        return view('dashboard.financiers.index', [
            'archived' => $archived,
            'tabCounts' => $this->tabCounts(),
            'showsCosts' => $costs,
        ]);
    }

    /** قيم عمود لقائمة الفلتر، تضيق حسب فلاتر الأعمدة الأخرى (مثل Excel). */
    public function filterOptions(Request $request)
    {
        $this->authorize('view', Financier::class);
        $column = (string) $request->string('column');
        [$expression, $type] = $this->filterColumns()[$column] ?? [null, null];
        // bool و enum خياراتهما ثابتة في رأس الجدول
        if ($type === null || $type === 'bool' || $type === 'enum') {
            return response()->json(['values' => [], 'truncated' => false]);
        }

        $filters = $this->decodeFilters($request->input('filters'));
        unset($filters[$column]);

        $query = $this->tableQuery()->where('financiers.archive', $this->archivedFlag($request));
        $this->applyColumnFilters($query, $filters);
        $query->whereRaw("{$expression} IS NOT NULL");
        if ($type === 'text') {
            $query->whereRaw("{$expression} <> ''");
        }
        if ($request->filled('q')) {
            $this->like($query, $expression, $type, (string) $request->string('q'));
        }

        $limit = min(max((int) $request->input('limit', 5000), 1), 5000);
        $order = $column === 'financier_number' ? "LPAD(MIN(financiers.financier_number), 10, '0')" : $expression;
        $values = $query->toBase()->select([])
            ->selectRaw("{$expression} as option_value")
            ->groupByRaw($expression)
            ->orderByRaw($order)
            ->limit($limit + 1)
            ->pluck('option_value');

        return response()->json(['values' => $values->take($limit)->values(), 'truncated' => $values->count() > $limit]);
    }

    /** تصدير Excel للممولين المطابقين للفلتر الحالي (بصلاحية «طباعة التقرير»). */
    public function export(Request $request)
    {
        $this->authorize('print', Financier::class);
        $archived = $this->archivedFlag($request);
        $financiers = $this->filteredQuery($request, $archived)->get();

        return Excel::download(
            new FinanciersExport($financiers, $this->showsCosts()),
            ($archived ? 'أرشيف الممولين ' : 'الممولين ').Carbon::now()->format('Y-m-d H-i-s').'.xlsx'
        );
    }

    /** أرقام في السجلات بدون ممول. */
    public function orphans()
    {
        $this->authorize('view', Financier::class);

        $orphans = Financier::recordsWithoutFinancier()
            ->selectRaw('records.financier_number, COUNT(*) as registered, SUM(CASE WHEN records.done = 1 THEN 1 ELSE 0 END) as done_count, MIN(records.date) as first_date, MAX(records.date) as last_date')
            ->groupBy('records.financier_number')
            ->orderByDesc('registered')
            ->orderByRaw("LPAD(records.financier_number, 10, '0')")
            ->toBase()
            ->get();

        return view('dashboard.financiers.orphans', ['orphans' => $orphans, 'tabCounts' => $this->tabCounts()]);
    }

    /** إنشاء ممول لرقم موجود في السجلات وبدون ممول. ينشئ ممولاً فقط ولا يلمس السجلات. */
    public function storeOrphan(Request $request)
    {
        $this->authorize('create', Financier::class);
        $data = $request->validate([
            'financier_number' => ['required', 'string', 'max:255', Rule::unique('financiers', 'financier_number'), function ($attribute, $value, $fail) {
                if (! Financier::recordsWithoutFinancier()->where('records.financier_number', $value)->exists()) {
                    $fail('لا توجد حالات بدون ممول بهذا الرقم.');
                }
            }],
            'name' => ['required', 'string', 'max:255'],
        ], [
            'financier_number.unique' => 'يوجد ممول بهذا الرقم.',
        ], $this->attributeNames());

        $financier = Financier::create($data);
        $this->log($request, 'create', 'تم اضافة ممول جديد [ '.$financier->name.' ]');

        return redirect()->route('financiers.orphans')
            ->with('success', 'تم اضافة الممول رقم '.Financier::displayNumber($financier->financier_number).'، ويمكن استكمال بياناته من صفحة الممولين');
    }

    /** الرقم المقترح، وهل الرقم المكتوب لممول آخر أو مستخدم في سجلات. */
    public function checkNumber(Request $request)
    {
        $user = $request->user();
        abort_unless($user->can('create', Financier::class) || $user->can('update', Financier::class), 403);

        $number = trim((string) $request->string('number'));
        $except = (int) $request->input('except');
        $exists = $number !== '' && Financier::where('financier_number', $number)
            ->when($except, fn (Builder $query) => $query->where('id', '<>', $except))
            ->exists();

        return response()->json([
            'suggested' => Financier::suggestedNumber(),
            'number' => $number,
            'exists' => $exists,
            'records_count' => Financier::recordsCountFor($number),
        ]);
    }

    public function create()
    {
        $this->authorize('create', Financier::class);
        $financier = new Financier(['financier_number' => (string) Financier::suggestedNumber()]);

        return view('dashboard.financiers.create', [
            'financier' => $financier,
            'orphanNumbers' => $this->orphanNumbers(),
            'linkedCount' => 0,
        ]);
    }

    public function store(Request $request, AllocationClient $allocations)
    {
        $this->authorize('create', Financier::class);
        $type = $this->requestedType($request);
        $upload = $this->checkedAttachment($request);
        $receipt = $this->checkedReceipt($request, new Financier);

        if ($type === Financier::TYPE_ASSOCIATION) {
            // الرقم من برنامج التخصيصات لا من الطلب؛ الاسم والمبلغ يعبّآن منه ويعدّلهما المستخدم
            $data = $request->validate($this->rules(), [], $this->attributeNames());
            $linked = $this->allocationData($request, $allocations, null);
            $number = Financier::associationNumber($linked['allocation_year'], $linked['allocation_number']);
            if (Financier::numberExists($number)) {
                throw ValidationException::withMessages(['allocation' => 'رقم الممول '.Financier::displayNumber($number).' مستخدم لممول آخر.']);
            }
            $data = ['financier_number' => $number] + $linked + $data;
        } else {
            $data = $request->validate(
                ['financier_number' => $this->externalNumberRules()] + $this->rules(),
                $this->messages(),
                $this->attributeNames()
            );
        }

        // الأرشفة لها مسارها وصلاحيتها: الممول الجديد غير مؤرشف دائماً
        $financier = $this->saveWithAttachment(new Financier, ['type' => $type] + $this->financierData($request, $data), $upload, $receipt, $request->user()->id);
        $this->log($request, 'create', 'تم اضافة ممول جديد [ '.$financier->name.' ]');

        return redirect()->route('financiers.index')->with('success', 'تم اضافة ممول جديد بنجاح، رقمه '.Financier::displayNumber($financier->financier_number));
    }

    /**
     * تخصيصات قسم الصحة لقائمة الاختيار (أحدث 100 مطابقة لـ q)، مع الممول المربوط بكل منها.
     * key: تخصيص بعينه (لإعادة الاختيار السابق). except: الممول الجاري تعديله.
     */
    public function allocations(Request $request, AllocationClient $client)
    {
        $user = $request->user();
        abort_unless($user->can('create', Financier::class) || $user->can('update', Financier::class), 403);
        $input = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'key' => ['nullable', 'regex:'.self::ALLOCATION_KEY]]);

        try {
            if (isset($input['key'])) {
                [$year, $budgetNumber] = array_map('intval', explode('-', $input['key']));
                $result = ['items' => $client->find($year, $budgetNumber), 'truncated' => false];
            } else {
                $result = $client->search((string) ($input['q'] ?? ''));
            }
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 503);
        }

        $except = (int) $request->input('except');
        $linked = Financier::whereNotNull('allocation_year')
            ->whereIn('allocation_number', $result['items']->pluck('budget_number')->all())
            ->when($except, fn (Builder $query) => $query->where('id', '<>', $except))
            ->get(['name', 'allocation_year', 'allocation_number'])
            ->mapWithKeys(fn (Financier $financier) => [$financier->allocation_year.'-'.$financier->allocation_number => $financier->name]);

        return response()->json([
            'allocations' => $result['items']->map(fn (array $item) => $item + [
                'financier_number' => Financier::associationNumber($item['year'], $item['budget_number']),
                'linked_to' => $linked[$item['key']] ?? null,
            ]),
            'truncated' => $result['truncated'],
        ]);
    }

    /** فتح مرفق التخصيص لمن يعرض الممولين. */
    public function attachment(Financier $financier)
    {
        $this->authorize('view', Financier::class);

        $path = (string) $financier->attachment_path;
        $extension = UploadedDocument::storedExtension($path, Financier::ATTACHMENT_DIRECTORY);
        abort_if($extension === null || ! Storage::disk(UploadedDocument::DISK)->exists($path), 404, 'لا يوجد مرفق لهذا الممول.');

        return UploadedDocument::response($path, $extension, (string) $financier->attachment_name, 'مرفق التخصيص', 'allocation-'.$financier->id);
    }

    /** فتح سند القبض لمن يعرض الممولين (عرض داخل المتصفح لا تنزيل). */
    public function receipt(Financier $financier)
    {
        $this->authorize('view', Financier::class);

        $path = (string) $financier->receipt_path;
        $extension = UploadedDocument::storedExtension($path, Financier::RECEIPT_DIRECTORY);
        abort_if($extension === null || ! Storage::disk(UploadedDocument::DISK)->exists($path), 404, 'لا يوجد سند قبض لهذا الممول.');

        return UploadedDocument::response($path, $extension, (string) $financier->receipt_name, 'سند القبض', 'receipt-'.$financier->id);
    }

    /** أقصى عدد إشعارات في رفعة واحدة. */
    private const MAX_NOTICES_PER_UPLOAD = 20;

    /**
     * رفع إشعارات صرف أو كشوف تحويل على الممول (اختيارية): ملف واحد أو عدة ملفات معاً (notices[]).
     * تُفحص كلها قبل حفظ أي منها، فإن رُفض ملف لا يُحفظ شيء.
     */
    public function storeNotice(Request $request, Financier $financier)
    {
        $this->authorize('update', Financier::class);
        $files = array_values(array_filter(array_merge(
            Arr::wrap($request->file('notices')),
            Arr::wrap($request->file('notice')),
        )));
        if ($files === []) {
            throw ValidationException::withMessages(['notices' => UploadedDocument::REASON_MISSING]);
        }
        if (count($files) > self::MAX_NOTICES_PER_UPLOAD) {
            throw ValidationException::withMessages(['notices' => 'الحد الأقصى '.self::MAX_NOTICES_PER_UPLOAD.' ملفاً في المرة الواحدة.']);
        }
        $checked = [];
        foreach ($files as $file) {
            UploadedDocument::checked($file, 'notices');
            $checked[] = [$file, UploadedDocument::verifiedExtension($file, 'notices')];
        }

        UploadedDocument::denyDirectWebAccess(FinancierNotice::DIRECTORY);
        $stored = [];
        try {
            foreach ($checked as [$file, $extension]) {
                $path = $file->storeAs(FinancierNotice::DIRECTORY, Str::random(40).'.'.$extension, UploadedDocument::DISK);
                abort_unless($path, 500, 'تعذر حفظ الملف على السيرفر.');
                $stored[] = $path;
                $financier->notices()->create([
                    'path' => $path,
                    'name' => mb_substr(UploadedDocument::safeName($file->getClientOriginalName(), $extension, 'إشعار صرف'), 0, 255),
                    'uploaded_by' => $request->user()->id,
                    'uploaded_by_name' => $request->user()->name,
                ]);
            }
        } catch (Throwable $exception) {
            Storage::disk(UploadedDocument::DISK)->delete($stored);
            $financier->notices()->whereIn('path', $stored)->delete();

            throw $exception;
        }
        $this->log($request, 'update', 'تم رفع '.count($stored).' إشعار صرف للممول [ '.$financier->name.' ]');

        return redirect()->to(route('financiers.edit', $financier->id).'#notices')->with('success', 'تم رفع '.count($stored).' ملف');
    }

    /** فتح إشعار لمن يعرض الممولين (داخل المتصفح). */
    public function showNotice(Financier $financier, FinancierNotice $notice)
    {
        $this->authorize('view', Financier::class);
        abort_unless($notice->financier_id === $financier->id, 404);

        $extension = UploadedDocument::storedExtension((string) $notice->path, FinancierNotice::DIRECTORY);
        abort_if($extension === null || ! Storage::disk(UploadedDocument::DISK)->exists($notice->path), 404, 'الملف غير موجود.');

        return UploadedDocument::response($notice->path, $extension, (string) $notice->name, 'إشعار صرف', 'notice-'.$notice->id);
    }

    public function destroyNotice(Request $request, Financier $financier, FinancierNotice $notice)
    {
        $this->authorize('update', Financier::class);
        abort_unless($notice->financier_id === $financier->id, 404);

        Storage::disk(UploadedDocument::DISK)->delete($notice->path);
        $notice->delete();
        $this->log($request, 'update', 'تم حذف إشعار صرف من الممول [ '.$financier->name.' ]');

        return redirect()->to(route('financiers.edit', $financier->id).'#notices')->with('success', 'تم حذف الإشعار');
    }

    public function edit(Financier $financier)
    {
        $this->authorize('update', Financier::class);

        return view('dashboard.financiers.edit', [
            'financier' => $financier,
            'orphanNumbers' => $this->orphanNumbers(),
            'linkedCount' => Financier::recordsCountFor($financier->financier_number),
        ]);
    }

    public function update(Request $request, Financier $financier, AllocationClient $allocations)
    {
        $this->authorize('update', Financier::class);
        // ممول الجمعية يبقى كذلك؛ والخارجي عند ربطه بتخصيص يأخذ رقم الجمعية ويتغير رقمه في كل سجلاته
        $renumber = null;
        $type = $financier->isAssociation() ? Financier::TYPE_ASSOCIATION : $this->requestedType($request);
        $upload = $this->checkedAttachment($request);
        $receipt = $this->checkedReceipt($request, $financier);

        if ($type === Financier::TYPE_ASSOCIATION) {
            $data = $request->validate($this->rules(), [], $this->attributeNames());
            // بدون اختيار جديد يبقى الربط كما هو، والاسم والمبلغ كما في النموذج
            if (! $financier->isAssociation() || $request->filled('allocation')) {
                $linked = $this->allocationData($request, $allocations, $financier);
                $data = $linked + $data;
                if (! $financier->isAssociation()) {
                    $newNumber = Financier::associationNumber($linked['allocation_year'], $linked['allocation_number']);
                    $taken = Financier::numberExists($newNumber)
                        || Record::where('financier_number', $newNumber)->exists();
                    if ($taken) {
                        throw ValidationException::withMessages(['allocation' => 'رقم الجمعية '.Financier::displayNumber($newNumber).' مستخدم لممول أو لسجلات أخرى، فلا يمكن نقل هذا الممول إليه.']);
                    }
                    $renumber = [(string) $financier->financier_number, $newNumber];
                    $data = ['financier_number' => $newNumber] + $data;
                }
            }
        } else {
            // قواعد الرقم تطبق عند تغييره فقط
            $numberRules = ['required'];
            if ((string) $request->input('financier_number') !== (string) $financier->financier_number) {
                $linked = Financier::recordsCountFor($financier->financier_number);
                $numberRules = $linked > 0
                    ? ['required', fn ($attribute, $value, $fail) => $fail('لا يمكن تغيير رقم ممول مرتبط بسجلات (عددها '.$linked.').')]
                    : $this->externalNumberRules($financier);
            }
            $data = $request->validate(['financier_number' => $numberRules] + $this->rules(), $this->messages(), $this->attributeNames());
        }

        // archive لا يتغير هنا: تعديل ممول مؤرشف يبقيه في الأرشيف
        $moved = 0;
        DB::transaction(function () use ($financier, $type, $request, $data, $upload, $receipt, $renumber, &$moved) {
            $this->saveWithAttachment($financier, ['type' => $type] + $this->financierData($request, $data), $upload, $receipt, $request->user()->id);
            if ($renumber) {
                // تحديث مباشر على الجدول: لا يمر بقفل المصروف لأن الرقم الجديد هو نفس الممول
                $moved = DB::table('records')->where('financier_number', $renumber[0])->update(['financier_number' => $renumber[1]]);
            }
        });
        Record::forgetFundedNumbers();
        $this->log($request, 'update', 'تم تعديل الممول [ '.$financier->name.' ]'.($renumber ? ' وتغيير رقمه من '.$renumber[0].' إلى '.$renumber[1]." في $moved سجل" : ''));

        return $this->backToTab($financier->archive)->with('success', 'تم تعديل بيانات الممول بنجاح'.($renumber ? '، ورقمه الجديد '.Financier::displayNumber($renumber[1]).' وتغير في '.$moved.' حالة' : ''));
    }

    public function destroy(Request $request, Financier $financier)
    {
        $this->authorize('delete', Financier::class);
        // مثل تغيير الرقم: حذف ممول مرتبط بسجلات يقطع ربطها، فيُؤرشف بدل الحذف
        if ($financier->isNumberLocked()) {
            return $this->backToTab($financier->archive)->with('danger', 'لا يمكن حذف ممول مرتبط بسجلات، يمكنك أرشفته');
        }
        $financier->delete();
        $this->log($request, 'delete', 'تم حذف الممول [ '.$financier->name.' ]');

        return $this->backToTab($financier->archive)->with('success', 'تم حذف الممول بنجاح');
    }

    /** type=all: الممولون المطابقون للفلتر الحالي. type=single: تقرير حالات ممول واحد. */
    public function print(Request $request)
    {
        $this->authorize('print', Financier::class);
        $request->validate(['type' => ['required', Rule::in(['all', 'single'])]]);

        if ($request->input('type') === 'single') {
            // تقرير بحالات المرضى: يحتاج عرض السجلات، والأرشيف لصاحب صلاحيته
            $this->authorize('view', Record::class);
            $financier = Financier::findOrFail($request->input('id'));
            $records = Record::where('financier_number', $financier->financier_number)
                ->when(! $request->user()->can('archive', Record::class), fn (Builder $query) => $query->where('archived', 0))
                ->orderBy('date')->orderBy('id')->get();
            // قيود ملف أعمدة المستخدم تسري على بيانات الحالات المطبوعة
            $records = $this->stripRows($records->map->toArray());
            $this->log($request, 'print', 'تم طباعة تقرير الممول [ '.$financier->name.' ]');

            return $this->pdf('dashboard.reports.financier', compact('financier', 'records'));
        }

        $archived = $this->archivedFlag($request);
        $query = $this->filteredQuery($request, $archived);
        $filtered = $request->filled('q') || $this->decodeFilters($request->input('filters')) !== [];
        $data = [
            'financiers' => (clone $query)->get(),
            'totals' => $this->totals($query)['totals'],
            'archived' => $archived,
            'filtered' => $filtered,
            'showsCosts' => $this->showsCosts(),
        ];
        $this->log($request, 'print', 'تم طباعة تقرير الممولين'.($archived ? ' (الأرشيف)' : '').($filtered ? ' حسب الفلتر' : ''));

        return $this->pdf('dashboard.reports.financiers', $data, 'A4-L');
    }

    /** أرشفة الممول أو استعادته. */
    public function archive(Request $request)
    {
        $this->authorize('update', Financier::class);
        $financier = Financier::findOrFail($request->input('id'));
        $wasArchived = (int) $financier->archive === 1;

        $financier->update(['archive' => $wasArchived ? 0 : 1]);

        return $this->backToTab($wasArchived)->with('success', $wasArchived ? 'تمت استعادة الممول بنجاح' : 'تم أرشفة الممول بنجاح');
    }

    // ===== الاستعلام والفلاتر =====

    /** التكلفة مجموعة من السجلات: صلاحية الأمور المالية وعمود «التكلفة»، ولا لمستخدم الفرع (يرى حالات فرعه فقط فالمتبقي مضلل). */
    private function showsCosts(): bool
    {
        $user = auth()->user();

        return ! $user->isBranchUser() && $user->can('financial', Record::class) && $this->columnAllowed('amount');
    }

    /** الأعمدة المسموح تصفيتها للمستخدم الحالي. */
    private function filterColumns(): array
    {
        $columns = ['financier_number' => [Financier::displayNumberSql(), 'text']] + self::FILTER_COLUMNS;

        return $this->showsCosts() ? $columns + self::COST_COLUMNS : $columns;
    }

    /** الممولون مع أعداد حالاتهم المسجلة والمنفذة. */
    private function tableQuery(): Builder
    {
        return Financier::query()->leftJoinSub(
            Financier::caseCounts()->toBase(),
            'case_counts',
            'case_counts.financier_number',
            '=',
            'financiers.financier_number'
        );
    }

    /** ما يعرضه الجدول، وهو نفسه ما يُطبع ويُصدّر. */
    private function filteredQuery(Request $request, int $archived): Builder
    {
        $query = $this->tableQuery()
            ->select('financiers.*')
            ->selectRaw('COALESCE(case_counts.registered, 0) as registered_cases, COALESCE(case_counts.done_count, 0) as done_cases')
            ->where('financiers.archive', $archived);
        if ($this->showsCosts()) {
            foreach (self::COST_COLUMNS as $name => [$expression]) {
                $query->selectRaw("{$expression} as {$name}");
            }
        }

        if ($request->filled('q')) {
            $term = (string) $request->string('q');
            $query->where(function (Builder $search) use ($term) {
                foreach (['financier_number', 'name', 'stage', 'maneger_name', 'amount_ils'] as $column) {
                    [$expression, $type] = $this->filterColumns()[$column];
                    $this->like($search, $expression, $type, $term, 'or');
                }
            });
        }
        $this->applyColumnFilters($query, $this->decodeFilters($request->input('filters')));

        return $query->orderByRaw("LPAD(financiers.financier_number, 10, '0')")->orderBy('financiers.id');
    }

    /** «يحتوي على»: النصوص بتوحيد الكتابة العربية (أ/ا، ة/ه، ى/ي). $expression من filterColumns() فقط. */
    private function like(Builder $query, string $expression, string $type, string $term, string $boolean = 'and'): void
    {
        // رقم الممول يُبحث فيه كما يُعرض وكما هو مخزّن
        if ($expression === Financier::displayNumberSql()) {
            $query->where(function (Builder $number) use ($expression, $term) {
                $this->like($number, "({$expression})", 'text', $term);
                $this->like($number, 'financiers.financier_number', 'text', $term, 'or');
            }, null, null, $boolean);

            return;
        }
        if ($type === 'text') {
            $expression = ArabicText::sqlNormalize($expression);
            $term = ArabicText::normalize($term);
        }
        $term = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], trim($term));
        $query->whereRaw("{$expression} LIKE ?", ['%'.$term.'%'], $boolean);
    }

    private function decodeFilters(mixed $filters): array
    {
        if (is_string($filters)) {
            $filters = json_decode($filters, true);
        }

        return is_array($filters) ? array_intersect_key($filters, $this->filterColumns()) : [];
    }

    /** القيم داخل العمود الواحد تُضم بـ OR، وبين الأعمدة AND. */
    private function applyColumnFilters(Builder $query, array $filters): void
    {
        foreach ($filters as $column => $filter) {
            if (! is_array($filter)) {
                continue;
            }
            [$expression, $type] = $this->filterColumns()[$column];
            $values = array_values(array_filter((array) ($filter['values'] ?? []), fn ($value) => is_scalar($value) && (string) $value !== ''));
            if ($type === 'number') {
                $values = array_values(array_filter($values, 'is_numeric'));
            } elseif ($type === 'bool') {
                $values = array_values(array_intersect(array_map('strval', $values), ['0', '1']));
            }
            $isList = $type !== 'bool';
            $empty = $isList && filter_var($filter['empty'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $nonEmpty = $isList && filter_var($filter['nonempty'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $contains = $isList && is_scalar($filter['contains'] ?? null) ? trim((string) $filter['contains']) : '';
            if (! $values && $contains === '' && ! $empty && ! $nonEmpty) {
                continue;
            }

            // الأعمدة الرقمية لا تُقارن بالنص الفارغ: MySQL يحوله إلى 0
            $query->where(function (Builder $group) use ($expression, $type, $values, $contains, $empty, $nonEmpty) {
                if ($values) {
                    $group->orWhereIn(DB::raw($expression), $values);
                }
                if ($contains !== '') {
                    $this->like($group, $expression, $type, $contains, 'or');
                }
                if ($empty) {
                    $group->orWhereRaw($type === 'text' ? "({$expression} IS NULL OR {$expression} = '')" : "{$expression} IS NULL");
                }
                if ($nonEmpty) {
                    $group->orWhereRaw($type === 'text' ? "({$expression} IS NOT NULL AND {$expression} <> '')" : "{$expression} IS NOT NULL");
                }
            });
        }
    }

    /** @return array{count: int, totals: array<string, float|int>} مجاميع كل المطابقين (لا الصفحة الظاهرة فقط). */
    private function totals(Builder $query): array
    {
        $base = (clone $query)->reorder()->toBase()->select([]);
        if ($this->showsCosts()) {
            foreach (self::COST_COLUMNS as $name => [$expression]) {
                $base->selectRaw("COALESCE(SUM({$expression}), 0) as {$name}");
            }
        }
        $row = $base->selectRaw(
            'COUNT(*) as financiers_count,'
            .' COALESCE(SUM(financiers.amount_ils), 0) as amount_ils,'
            .' COALESCE(SUM(financiers.number_cases), 0) as number_cases,'
            .' COALESCE(SUM(case_counts.registered), 0) as registered_cases,'
            .' COALESCE(SUM(case_counts.done_count), 0) as done_cases'
        )->first();

        return [
            'count' => (int) $row->financiers_count,
            'totals' => [
                'amount_ils' => (float) $row->amount_ils,
                'number_cases' => (int) $row->number_cases,
                'registered_cases' => (int) $row->registered_cases,
                'done_cases' => (int) $row->done_cases,
            ] + ($this->showsCosts() ? ['cost_total' => (float) $row->cost_total, 'remaining' => (float) $row->remaining] : []),
        ];
    }

    private function tabCounts(): array
    {
        return [
            'current' => Financier::where('archive', 0)->count(),
            'archived' => Financier::where('archive', 1)->count(),
            'orphans' => Financier::recordsWithoutFinancier()->distinct()->count('records.financier_number'),
        ];
    }

    private function orphanNumbers(): Collection
    {
        return Financier::recordsWithoutFinancier()->distinct()
            ->orderByRaw("LPAD(records.financier_number, 10, '0')")
            ->pluck('records.financier_number');
    }

    /** الصفحة تستخدم archive في الرابط، ومكون الجدول يرسل archived مع الفلاتر والتصدير والطباعة. */
    private function archivedFlag(Request $request): int
    {
        return (int) ($request->boolean('archived') || $request->boolean('archive'));
    }

    // ===== التحقق والحفظ =====

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'amount_ils' => ['required', 'numeric', 'between:-99999999.99,99999999.99'],
            'stage' => ['nullable', 'string', 'max:255'],
            'maneger_name' => ['nullable', 'string', 'max:255'],
            'number_cases' => ['nullable', 'integer', 'between:-2147483648,2147483647'],
        ] + array_fill_keys(array_keys(Financier::FLAGS), ['nullable', 'in:on']);
    }

    private function externalNumberRules(?Financier $financier = null): array
    {
        return ['required', 'integer', 'min:1', 'max:'.(Financier::ASSOCIATION_FLOOR - 1), Rule::unique('financiers', 'financier_number')->ignore($financier?->id)];
    }

    private function messages(): array
    {
        return ['financier_number.max' => 'رقم الممول الخارجي أقل من 8 خانات (الأرقام الأطول لممولي الجمعية).'];
    }

    private function requestedType(Request $request): string
    {
        $request->validate(['type' => ['nullable', Rule::in(array_keys(Financier::TYPES))]]);

        return $request->input('type') ?: Financier::TYPE_EXTERNAL;
    }

    /**
     * التخصيص المختار كما يعيده برنامج التخصيصات الآن: السنة ورقم الموازنة (وبعد التأكد أنه قابل للربط).
     *
     * @throws ValidationException
     */
    private function allocationData(Request $request, AllocationClient $client, ?Financier $financier): array
    {
        $fail = fn (string $message) => throw ValidationException::withMessages(['allocation' => $message]);
        $key = (string) $request->input('allocation');
        if (! preg_match(self::ALLOCATION_KEY, $key)) {
            $fail('اختر التخصيص من القائمة.');
        }

        try {
            $matches = $client->find(...array_map('intval', explode('-', $key)));
        } catch (RuntimeException $exception) {
            $fail($exception->getMessage());
        }
        if ($matches->isEmpty()) {
            $fail('التخصيص المختار غير موجود في برنامج التخصيصات.');
        }
        if ($matches->count() > 1 || $matches[0]['ambiguous']) {
            $fail('لهذا الرقم أكثر من مؤسسة في برنامج التخصيصات، صححه هناك ثم أعد الاختيار.');
        }
        $item = $matches[0];
        if ($financier?->isAssociation() && ((int) $financier->allocation_year !== $item['year'] || (int) $financier->allocation_number !== $item['budget_number'])) {
            $fail('رقم تخصيص ممول الجمعية لا يتغير، ويمكن إعادة اختيار التخصيص نفسه لتحديث الاسم والمبلغ.');
        }
        $other = Financier::where('allocation_year', $item['year'])->where('allocation_number', $item['budget_number'])
            ->when($financier, fn (Builder $query) => $query->where('id', '<>', $financier->id))
            ->first();
        if ($other) {
            $fail('هذا التخصيص مربوط بالممول «'.$other->name.'» رقم '.Financier::displayNumber($other->financier_number).'.');
        }

        return [
            'allocation_year' => $item['year'],
            'allocation_number' => $item['budget_number'],
        ];
    }

    /** يفحص المرفق (إن أُرسل) قبل أي حفظ. يرجع [الملف، امتداده] أو null. */
    private function checkedAttachment(Request $request): ?array
    {
        if ($request->file('attachment') === null) {
            return null;
        }
        $file = UploadedDocument::file($request, 'attachment', false);

        return [$file, UploadedDocument::verifiedExtension($file, 'attachment')];
    }

    /**
     * سند القبض: إلزامي عند تحديد «دفع المشروع»، إما برفع ملف الآن أو بسند مرفوع سابقاً.
     * يرجع [الملف، امتداده] أو null. @throws ValidationException
     */
    private function checkedReceipt(Request $request, Financier $financier): ?array
    {
        $upload = null;
        if ($request->file('receipt') !== null) {
            $file = UploadedDocument::file($request, 'receipt', false);
            $upload = [$file, UploadedDocument::verifiedExtension($file, 'receipt')];
        }
        // يُلزم السند عند تحديد القبض لأول مرة (الممولون المقبوضون سابقاً لا يُطلب منهم عند تعديل غيره)
        $alreadyReceived = $financier->exists && (int) $financier->push_project === 1;
        if ($request->has('push_project') && ! $alreadyReceived && $upload === null && ! $financier->hasReceipt()) {
            throw ValidationException::withMessages(['receipt' => Financier::REASON_NEEDS_RECEIPT]);
        }

        return $upload;
    }

    /** يحفظ الممول، ومعه المرفق وسند القبض الجديدان إن وُجدا (ويحذف السابق بعد نجاح الحفظ). */
    private function saveWithAttachment(Financier $financier, array $data, ?array $upload, ?array $receipt = null, ?int $userId = null): Financier
    {
        $old = $financier->attachment_path;
        $oldReceipt = $financier->receipt_path;
        $receiptPath = null;
        if ($receipt) {
            [$file, $extension] = $receipt;
            UploadedDocument::denyDirectWebAccess(Financier::RECEIPT_DIRECTORY);
            $receiptPath = $file->storeAs(Financier::RECEIPT_DIRECTORY, Str::random(40).'.'.$extension, UploadedDocument::DISK);
            abort_unless($receiptPath, 500, 'تعذر حفظ الملف على السيرفر.');
            $financier->forceFill([
                'receipt_path' => $receiptPath,
                'receipt_name' => mb_substr(UploadedDocument::safeName($file->getClientOriginalName(), $extension, 'سند القبض'), 0, 255),
                'receipt_uploaded_at' => now(),
                'receipt_uploaded_by' => $userId,
            ]);
        }
        $path = null;
        if ($upload) {
            [$file, $extension] = $upload;
            UploadedDocument::denyDirectWebAccess(Financier::ATTACHMENT_DIRECTORY);
            $path = $file->storeAs(Financier::ATTACHMENT_DIRECTORY, Str::random(40).'.'.$extension, UploadedDocument::DISK);
            abort_unless($path, 500, 'تعذر حفظ الملف على السيرفر.');
            $financier->forceFill([
                'attachment_path' => $path,
                'attachment_name' => mb_substr(UploadedDocument::safeName($file->getClientOriginalName(), $extension, 'مرفق التخصيص'), 0, 255),
            ]);
        }

        try {
            $financier->fill($data)->save();
        } catch (Throwable $exception) {
            foreach ([$path, $receiptPath] as $created) {
                if ($created) {
                    Storage::disk(UploadedDocument::DISK)->delete($created);
                }
            }

            throw $exception;
        }
        if ($path && $old) {
            Storage::disk(UploadedDocument::DISK)->delete($old);
        }
        if ($receiptPath && $oldReceipt) {
            Storage::disk(UploadedDocument::DISK)->delete($oldReceipt);
        }

        return $financier;
    }

    private function attributeNames(): array
    {
        return [
            'financier_number' => 'رقم الممول',
            'name' => 'الاسم',
            'type' => 'نوع الممول',
            'attachment' => 'مرفق التخصيص',
            'receipt' => 'سند القبض',
            'notice' => 'الإشعار',
            'notices' => 'الإشعارات',
            'stage' => 'المرحلة',
            'maneger_name' => 'المدير',
            'amount_ils' => 'المبلغ',
            'number_cases' => 'عدد الحالات',
        ];
    }

    /** الحقول المقبولة فقط (بدون archive)، وكل علم غير مرسل = 0. */
    private function financierData(Request $request, array $validated): array
    {
        foreach (array_keys(Financier::FLAGS) as $flag) {
            $validated[$flag] = $request->has($flag) ? 1 : 0;
        }

        return $validated;
    }

    private function backToTab(mixed $archived)
    {
        return redirect()->route('financiers.index', $archived ? ['archive' => 1] : []);
    }

    private function pdf(string $view, array $data, string $format = 'A4')
    {
        return PDF::loadView($view, $data, [], [
            'mode' => 'utf-8',
            'format' => $format,
            'default_font_size' => 14,
            'default_font' => 'Arial',
        ])->stream();
    }

    private function log(Request $request, string $type, string $message): void
    {
        Logs::create([
            'type' => $type,
            'message' => Str::limit($message, 250, '…'),
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);
    }
}
