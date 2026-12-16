<?php

namespace App\Http\Controllers;

use App\Exports\RecordImportTemplate;
use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Financier;
use App\Models\Record;
use App\Services\RecordImport\ImportAnalyzer;
use App\Services\RecordImport\ImportColumns;
use App\Services\RecordImport\ImportException;
use App\Services\RecordImport\ImportFileParser;
use App\Services\RecordImport\ImportPreviewStore;
use App\Services\RecordImport\RecordImporter;
use App\Support\RecordRules;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

/**
 * استيراد الإكسيل (خطة 2.6): صفحة مستقلة، نموذج يتولد من النظام، رفع وفحص، ثم تأكيد.
 * لا يُكتب شيء في القاعدة قبل التأكيد. بصلاحية records.import ولغير الفروع،
 * وبنفس قيود نموذج الإضافة (RecordFormController): ملف أعمدة يخفي حقلاً إجبارياً يمنع، والمؤسسة تحتاج رقم الممول.
 */
class RecordImportController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public const MAX_FILE_KB = 5120;

    public const EXPIRED = 'انتهت صلاحية نتيجة الفحص أو أُلغيت. ارفع الملف من جديد.';

    public const IN_PROGRESS = 'هذا الملف قيد الاستيراد الآن. تأكد من صفحة «جديد» قبل رفعه مرة أخرى.';

    public const ALREADY_IMPORTED = 'تم استيراد هذا الملف من قبل، ولم يُستورد مرة ثانية.';

    public const CHANGED = 'تغيرت البيانات في النظام بعد الفحص. راجع النتيجة المحدثة ثم أكد.';

    public const NOTHING_VALID = 'لا يوجد صف صحيح للاستيراد.';

    public const HAS_ERRORS = 'في الملف صفوف فيها أخطاء. صلّحها وأعد الرفع، أو اختر استيراد الصفوف الصحيحة فقط.';

    public const FAILED = 'تعذر الاستيراد ولم يُحفظ شيء. حاول مرة أخرى.';

    public function __construct(
        private readonly ImportPreviewStore $store,
        private readonly RecordImporter $importer,
    ) {
    }

    /** مسار الرفع القديم: يقود إلى الصفحة الجديدة. */
    public function import(Request $request): RedirectResponse
    {
        $this->guard($request);

        return $this->toPage()->with('import_info', 'صار الاستيراد من هذه الصفحة. نزّل النموذج الجديد ثم ارفعه.');
    }

    public function page(Request $request)
    {
        $this->guard($request);
        $this->store->prune();

        $writable = $this->writableFields($request);
        $refusal = $this->refusal($writable);
        $userId = $request->user()->id;
        $token = $request->query('preview');
        $analysis = $fileName = $expired = $alreadyImported = null;

        if ($token !== null && $refusal === null) {
            $preview = $this->store->get($userId, $token);
            if ($preview !== null) {
                $analysis = $this->analyzer($request, $writable)->analyze($preview['file']);
                $fileName = $preview['name'];
            } elseif ($this->store->result($userId, $token) !== null) {
                $alreadyImported = self::ALREADY_IMPORTED;
            } else {
                $expired = $this->store->isClaimed($userId, $token) ? self::IN_PROGRESS : self::EXPIRED;
            }
        }

        $mayName = $this->columnAllowed('financier');

        return response()->view('dashboard.records.import.page', [
            'refusal' => $refusal,
            'analysis' => $analysis,
            'token' => $token,
            'fileName' => $fileName,
            'notice' => $expired ?? $alreadyImported,
            'mayAddOrganisation' => $this->mayAddOrganisation(),
            'organisations' => $analysis === null ? collect() : $this->organisations($mayName),
            'suggestedNumber' => $analysis === null ? null : Financier::suggestedNumber(),
            'maxRows' => ImportFileParser::MAX_ROWS,
            'maxFileKb' => self::MAX_FILE_KB,
        ])->header('Cache-Control', 'no-store, private');
    }

    public function template(Request $request)
    {
        $this->guard($request);
        $writable = $this->writableFields($request);
        if ($refusal = $this->refusal($writable)) {
            return $this->toPage()->with('import_error', $refusal);
        }

        $spreadsheet = (new RecordImportTemplate($writable))->spreadsheet();

        return response()->streamDownload(function () use ($spreadsheet) {
            (new Xlsx($spreadsheet))->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, 'نموذج استيراد الحالات.xlsx', [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'no-store, private',
        ]);
    }

    /** رفع الملف وقراءته وحفظ قيمه مؤقتاً، ثم عرض نتيجة الفحص (بدون أي كتابة في القاعدة). */
    public function preview(Request $request, ImportFileParser $parser): RedirectResponse
    {
        $this->guard($request);
        $writable = $this->writableFields($request);
        if ($refusal = $this->refusal($writable)) {
            return $this->toPage()->with('import_error', $refusal);
        }

        $validator = Validator::make($request->all(), [
            'file' => ['required', 'file', 'extensions:xlsx', 'max:'.self::MAX_FILE_KB],
        ], [
            'required' => 'اختر ملف الإكسيل أولاً',
            'file' => 'تعذر رفع الملف',
            'uploaded' => 'تعذر رفع الملف، قد يكون حجمه أكبر من المسموح',
            'extensions' => 'الملف يجب أن يكون بصيغة xlsx',
            'max' => 'حجم الملف أكبر من '.(self::MAX_FILE_KB / 1024).' ميغابايت',
        ]);
        if ($validator->fails()) {
            return $this->toPage()->withErrors($validator);
        }
        $upload = $request->file('file');

        try {
            $file = $parser->parse($upload->getRealPath());
        } catch (ImportException $exception) {
            return $this->toPage()->withErrors(['file' => $exception->getMessage()]);
        }

        // عمود إجباري غير موجود: لا معنى لعرض نفس الخطأ على كل صف
        $missing = array_diff(array_intersect(RecordRules::REQUIRED, $writable), array_keys($file['columns']));
        if ($missing !== []) {
            return $this->toPage()->withErrors(['file' => 'أعمدة إجبارية غير موجودة في الملف: '.ImportColumns::labels($missing).'. نزّل النموذج وانسخ البيانات إليه.']);
        }

        $userId = $request->user()->id;
        $this->store->prune();
        $this->store->discardPending($userId);
        $token = $this->store->put($userId, [
            'name' => mb_substr(mb_scrub($upload->getClientOriginalName()), 0, 150),
            'file' => $file,
        ]);

        return $this->toPage($token);
    }

    public function confirm(Request $request): RedirectResponse
    {
        $this->guard($request);
        $userId = $request->user()->id;
        $token = is_string($request->input('token')) ? $request->input('token') : '';

        if ($request->input('action') === 'cancel') {
            $this->store->discard($userId, $token);

            return $this->toPage()->with('import_info', 'أُلغي الاستيراد ولم يُحفظ شيء.');
        }

        $writable = $this->writableFields($request);
        if ($refusal = $this->refusal($writable)) {
            return $this->toPage()->with('import_error', $refusal);
        }

        $preview = $this->store->get($userId, $token);
        if ($preview === null) {
            // استُورد من قبل أو قيد الاستيراد (الصفحة تعرض السبب)، وإلا فقد انتهت صلاحيته
            return $this->store->isClaimed($userId, $token) || $this->store->result($userId, $token) !== null
                ? $this->toPage($token)
                : $this->toPage()->with('import_error', self::EXPIRED);
        }

        set_time_limit(300);
        $analysis = $this->analyzer($request, $writable)->analyze($preview['file']);
        if (! hash_equals($analysis['signature'], (string) $request->input('signature'))) {
            return $this->toPage($token)->with('import_error', self::CHANGED)->withInput();
        }
        if ($analysis['valid'] === []) {
            return $this->toPage($token)->with('import_error', self::NOTHING_VALID);
        }
        if ($analysis['errors'] !== [] && ! $request->boolean('only_valid')) {
            return $this->toPage($token)->with('import_error', self::HAS_ERRORS)->withInput();
        }

        try {
            $organisation = $this->importer->organisation($request->all(), $this->mayAddOrganisation());
        } catch (ValidationException $exception) {
            return $this->toPage($token)->withFragment('importConfirm')->withErrors($exception->errors())->withInput();
        }

        if (! $this->store->claim($userId, $token)) {
            return $this->toPage($token);
        }
        try {
            $result = $this->importer->import($analysis['valid'], $organisation, $request->user(), $preview['name']);
        } catch (Throwable $exception) {
            $this->store->release($userId, $token);
            report($exception);

            return $this->toPage($token)->with('import_error', self::FAILED)->withInput();
        }
        $result += ['skipped' => count($analysis['errors'])];
        $this->store->complete($userId, $token, $result);

        return $this->toPage()->with('import_result', $result);
    }

    private function guard(Request $request): void
    {
        $this->authorize('import', Record::class);
        $this->denyBranchUser($request);
    }

    /** حقول الاستيراد التي يحق للمستخدم كتابتها (نفس قاعدة نموذج الإضافة). */
    private function writableFields(Request $request): array
    {
        return array_values(array_filter(ImportColumns::fields(), fn (string $field) =>
            $this->columnAllowed($field === 'branch_id' ? 'branch_name' : $field)
            && ($field !== 'date' || $request->user()->can('date', Record::class))));
    }

    /** سبب منع المستخدم من الاستيراد، أو null. */
    private function refusal(array $writable): ?string
    {
        $hidden = array_diff(RecordRules::REQUIRED, $writable, ['date', 'nomination_source']);
        if ($hidden !== []) {
            return 'لا يمكنك استيراد الحالات لأن ملف أعمدتك يخفي حقولاً إجبارية: '.ImportColumns::labels($hidden);
        }

        // كل صف مستورد جهته «مؤسسة»
        return $this->mayAssignFinancier() ? null : RecordFormController::REASON_ORGANISATION_NEEDS_NUMBER;
    }

    private function analyzer(Request $request, array $writable): ImportAnalyzer
    {
        $duplicateColumns = array_values(array_filter(['date', 'operation', 'doctor', 'branch_name'], fn (string $column) => $this->columnAllowed($column)));

        return new ImportAnalyzer($request->user(), $writable, $duplicateColumns);
    }

    private function mayAddOrganisation(): bool
    {
        return $this->columnAllowed('financier') && $this->mayAssignFinancier();
    }

    /** الأسماء لمن يحق له عمود «اسم الممول» فقط. */
    private function organisations(bool $withNames)
    {
        return Financier::query()
            ->orderBy('archive')
            ->orderByRaw('CAST(financier_number AS UNSIGNED), financier_number')
            ->get(['financier_number', 'name', 'archive'])
            ->map(fn (Financier $financier) => [
                'number' => (string) $financier->financier_number,
                'label' => $this->shownNumber((string) $financier->financier_number)
                    .($withNames ? ' - '.$financier->name : '')
                    .($financier->archive ? ' (مؤرشف)' : ''),
            ]);
    }

    /** رقم ممول الجمعية يظهر «رقم الموازنة · السنة»، والقيمة المرسلة تبقى المخزنة. */
    private function shownNumber(string $number): string
    {
        $parts = Financier::numberParts($number);

        return $parts['year'] ? "\u{2066}{$parts['number']} · {$parts['year']}\u{2069}" : $number;
    }

    private function toPage(?string $token = null): RedirectResponse
    {
        return redirect()->route('records.import.page', $token === null || $token === '' ? [] : ['preview' => $token]);
    }
}
