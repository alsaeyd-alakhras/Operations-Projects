<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Support\ArabicText;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** طلبات النموذج المساعدة (خطة 1.4 و1.5 و2.3): الهوية المكررة، الأطباء، المؤسسات. */
class RecordLookupController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** أقصى عدد سجلات سابقة تُعرض تفاصيلها. */
    private const DUPLICATE_LIMIT = 10;

    /**
     * السجلات السابقة بنفس رقم الهوية (للتنبيه قبل الحفظ، لا منع).
     * قيد الفرع يطبقه الموديل، وتفاصيل الأرشيف بصلاحيته، وكل قيمة بحسب عمودها.
     */
    public function duplicate(Request $request): JsonResponse
    {
        $this->authorizeForm($request);
        abort_unless($this->columnAllowed('patient_ID'), 403);
        $data = $request->validate([
            'patient_ID' => ['required', 'string', 'max:255'],
            'ignore' => ['nullable', 'integer'],
        ]);

        $query = Record::query()
            ->whereRaw('TRIM(patient_ID) = ?', [trim($data['patient_ID'])])
            ->when($data['ignore'] ?? null, fn ($query, $id) => $query->whereKeyNot($id));
        $total = (clone $query)->count();

        $hiddenArchived = 0;
        if (! $request->user()->can('archive', Record::class)) {
            $hiddenArchived = (clone $query)->where('archived', 1)->count();
            $query->where('archived', 0);
        }

        $mayView = $request->user()->can('view', Record::class);
        $columns = array_filter(['date', 'operation', 'doctor', 'branch_name'], fn (string $column) => $this->columnAllowed($column));

        $records = $query->with('branch')->orderByDesc('date')->orderByDesc('id')->limit(self::DUPLICATE_LIMIT)->get()
            ->map(function (Record $record) use ($columns, $mayView) {
                $row = ['id' => $record->id, 'name' => $record->name];
                foreach ($columns as $column) {
                    $row[$column] = $column === 'branch_name' ? $record->branch?->name : $record->{$column};
                }

                return $row + [
                    'stage_label' => $record->stage_label,
                    'url' => $mayView ? route(Record::STAGE_ROUTES[$record->stage], ['focus' => $record->id]) : null,
                ];
            });

        return response()->json(['total' => $total, 'hidden_archived' => $hiddenArchived, 'records' => $records]);
    }

    /** أسماء الأطباء لقائمة الاختيار، مع الصيغ المدمجة ليجدها البحث. */
    public function doctors(Request $request): JsonResponse
    {
        $this->authorizeForm($request);
        $this->denyBranchUser($request);
        abort_unless($this->columnAllowed('doctor'), 403);

        $doctors = Doctor::orderBy('name')->get()
            ->map(fn (Doctor $doctor) => ['name' => $doctor->name, 'aliases' => array_values($doctor->aliases ?? [])]);

        return response()->json(['doctors' => $doctors]);
    }

    /** قائمة المؤسسات (الممولين) للاختيار. الأسماء لمن يحق له عمود «اسم الممول» فقط. */
    public function organisations(Request $request): JsonResponse
    {
        $this->authorizeOrganisations($request);
        $names = $this->columnAllowed('financier');

        // الفعّالة أولاً ثم المؤرشفة، وكلٌّ بترتيب الرقم
        $organisations = Financier::query()
            ->orderByRaw('COALESCE(archive, 0), CAST(financier_number AS UNSIGNED), financier_number')
            ->get(['financier_number', 'name', 'archive'])
            ->map(fn (Financier $financier) => [
                'number' => (string) $financier->financier_number,
                'name' => $names ? $financier->name : null,
                'archived' => (bool) $financier->archive,
            ]);

        return response()->json(['organisations' => $organisations]);
    }

    /** إضافة مؤسسة من النموذج: ممول باسم ورقم فقط، تُستكمل بياناته من صفحة الممولين. */
    public function storeOrganisation(Request $request): JsonResponse
    {
        $this->authorizeOrganisations($request);
        abort_unless($this->columnAllowed('financier'), 403);

        if (is_string($request->input('name'))) {
            $request->merge(['name' => ArabicText::squish($request->input('name'))]);
        }
        $data = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:255'],
            // ما يُضاف من النموذج ممول خارجي: رقمه تحت حد أرقام الجمعية
            'financier_number' => ['required', 'integer', 'min:1', 'max:'.(Financier::ASSOCIATION_FLOOR - 1)],
            'confirmed' => ['nullable', 'boolean'],
        ], [
            'required' => 'حقل «:attribute» مطلوب',
            'integer' => 'حقل «:attribute» يجب أن يكون رقماً صحيحاً',
            'min' => 'حقل «:attribute» يجب أن يكون أكبر من صفر',
            'max' => 'قيمة «:attribute» أكبر أو أطول من المسموح',
            'string' => 'حقل «:attribute» يجب أن يكون نصاً',
            'financier_number.max' => 'رقم الممول الخارجي أقل من '.Financier::ASSOCIATION_FLOOR.' (الأرقام الأكبر لممولي الجمعية)',
        ], ['name' => 'اسم المؤسسة', 'financier_number' => 'رقم الممول'])->validate();
        $number = (string) (int) $data['financier_number'];

        if ($existing = Financier::where('financier_number', $number)->first()) {
            return $this->refuse('financier_number', 'الرقم '.$number.' مستخدم للممول «'.$existing->name.'»');
        }
        $key = ArabicText::normalize($data['name']);
        $same = Financier::get(['financier_number', 'name'])->first(fn (Financier $financier) => ArabicText::normalize($financier->name) === $key);
        if ($same) {
            return $this->refuse('name', 'المؤسسة موجودة باسم «'.$same->name.'» برقم '.$same->financier_number.'، اخترها من القائمة');
        }
        $count = Financier::recordsCountFor($number);
        if ($count > 0 && ! $request->boolean('confirmed')) {
            return $this->refuse('financier_number', $this->orphanWarning($number, $count), ['needs_confirmation' => true, 'records_count' => $count]);
        }

        $financier = Financier::create(['financier_number' => $number, 'name' => $data['name']]);
        Logs::create([
            'type' => 'create',
            'message' => 'تم اضافة ممول جديد [ '.$financier->name.' ]',
            'user_id' => $request->user()->id,
            'user_name' => $request->user()->name,
        ]);

        return response()->json(['organisation' => ['number' => $number, 'name' => $financier->name, 'archived' => false]], 201);
    }

    /** رقم الممول المقترح، وحالة رقم مكتوب: مستخدم لممول، أو في سجلات بلا ممول. */
    public function checkFinancierNumber(Request $request): JsonResponse
    {
        $this->authorizeOrganisations($request);
        $data = $request->validate(['number' => ['nullable', 'integer', 'min:0', 'max:999999999999']]);
        $number = isset($data['number']) ? (string) (int) $data['number'] : null;

        $financier = $number === null ? null : Financier::where('financier_number', $number)->first();
        $count = $number === null || $financier ? 0 : Financier::recordsCountFor($number);

        return response()->json([
            'suggested' => Financier::suggestedNumber(),
            'number' => $number,
            'exists' => (bool) $financier,
            'name' => $financier && $this->columnAllowed('financier') ? $financier->name : null,
            'records_count' => $count,
            'warning' => $count > 0 ? $this->orphanWarning($number, $count) : null,
        ]);
    }

    private function orphanWarning(string $number, int $count): string
    {
        return 'الرقم '.$number.' مستخدم في '.$count.' من السجلات بدون ممول، وستُحسب كلها على هذه المؤسسة';
    }

    private function refuse(string $field, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'errors' => [$field => [$message]]] + $extra, 422);
    }

    /** المساعدات لمن يضيف أو يعدّل السجلات (لا تحتاج صلاحيات الأطباء أو الممولين). */
    private function authorizeForm(Request $request): void
    {
        abort_unless($request->user()->can('create', Record::class) || $request->user()->can('update', Record::class), 403);
    }

    private function authorizeOrganisations(Request $request): void
    {
        $this->authorizeForm($request);
        $this->denyBranchUser($request);
        abort_unless($this->mayAssignFinancier(), 403);
    }
}
