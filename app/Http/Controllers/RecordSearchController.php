<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Services\RecordSearch;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * «موجود في صفحات أخرى» (خطة 2.2): أين توجد الحالة التي يُبحث عنها خارج الصفحة الحالية.
 * بقيد الفرع، ولا يطابق ولا يرجع إلا الأعمدة المسموحة، وبدون records.archive
 * لا يُقال عن الحالات المغلقة إلا عددها.
 */
class RecordSearchController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** أقصى عدد معروض من كل صفحة (العدد الكامل يرجع دائماً). */
    public const PER_STAGE = 8;

    /** أعمدة تظهر بجانب الاسم في النتيجة، كل واحد إن كان مسموحاً. */
    private const DETAIL_COLUMNS = ['patient_ID', 'phone_number1', 'phone_number2', 'date'];

    public function index(Request $request): JsonResponse
    {
        $this->authorize('view', Record::class);
        $stage = $request->input('stage') ?: Record::STAGE_NEW;
        abort_unless(is_string($stage) && array_key_exists($stage, Record::STAGES), 422);
        $this->authorizeArchive($stage === Record::STAGE_ARCHIVED ? 1 : 0);

        if ($request->filled('focus')) {
            return response()->json(['focus' => $this->locate((int) $request->input('focus'))]);
        }

        $allowed = fn (string $column) => $this->columnAllowed($column);
        $criteria = RecordSearch::identityCriteria($request->input('q'), $request->input('filters'), $allowed);
        if ($criteria === null) {
            return response()->json(['active' => false, 'here' => 0, 'total' => 0, 'pages' => [], 'results' => [], 'archive_hidden' => 0]);
        }

        // استعلام واحد خفيف (الرقم والصفحة) لكل المطابقات، ثم تفاصيل المعروض منها فقط
        $query = Record::query();
        RecordSearch::applyIdentity($query, $criteria, $allowed);
        $matches = $query->toBase()
            ->select('records.id')
            ->selectRaw(Record::stageSql().' as record_stage')
            ->orderByDesc('records.date')
            ->orderByDesc('records.id')
            ->get()
            ->groupBy('record_stage');

        $here = $matches->get($stage)?->count() ?? 0;
        $mayArchive = $request->user()->can('archive', Record::class);
        $archiveHidden = 0;
        $pages = [];
        $shown = [];
        foreach (Record::STAGES as $key => $label) {
            $found = $matches->get($key);
            if ($key === $stage || ! $found) {
                continue;
            }
            if ($key === Record::STAGE_ARCHIVED && ! $mayArchive) {
                $archiveHidden = $found->count();

                continue;
            }
            $pages[] = ['stage' => $key, 'stage_label' => $label, 'count' => $found->count()];
            foreach ($found->take(self::PER_STAGE) as $match) {
                $shown[$match->id] = $key;
            }
        }

        return response()->json([
            'active' => true,
            'here' => $here,
            'total' => array_sum(array_column($pages, 'count')),
            'pages' => $pages,
            'results' => $this->results($shown),
            'archive_hidden' => $archiveHidden,
        ]);
    }

    /** @param  array<int, string>  $shown  رقم السجل => صفحته، بترتيب العرض */
    private function results(array $shown): array
    {
        if ($shown === []) {
            return [];
        }
        $columns = array_values(array_filter(self::DETAIL_COLUMNS, fn (string $column) => $this->columnAllowed($column)));
        $records = Record::query()
            ->whereIn('records.id', array_keys($shown))
            ->get(array_merge(['id', 'name', 'archived', 'closure_reason'], $columns))
            ->keyBy('id');

        $results = [];
        foreach ($shown as $id => $stage) {
            if (! $record = $records->get($id)) {
                continue;
            }
            $row = ['id' => $id, 'name' => $record->name];
            foreach ($columns as $column) {
                $row[$column] = $record->{$column};
            }
            // المغلقة لا تصل هنا إلا لمن يملك records.archive
            if ($stage === Record::STAGE_ARCHIVED && $this->columnAllowed('closure_reason')) {
                $row['closure_reason_label'] = $record->closure_reason_label;
            }
            $results[] = $row + $this->place($id, $stage);
        }

        return $results;
    }

    /** أين صارت حالة «العرض المفرد»؛ null = غير موجودة أو خارج ما يراه المستخدم. */
    private function locate(int $id): ?array
    {
        $record = Record::query()->find($id);
        if (! $record) {
            return null;
        }
        $stage = $record->stage;
        if ($stage === Record::STAGE_ARCHIVED && ! auth()->user()->can('archive', Record::class)) {
            return ['stage' => $stage, 'stage_label' => Record::STAGES[$stage], 'url' => null];
        }

        return ['name' => $record->name] + $this->place($id, $stage);
    }

    private function place(int $id, string $stage): array
    {
        return [
            'stage' => $stage,
            'stage_label' => Record::STAGES[$stage],
            'url' => route(Record::STAGE_ROUTES[$stage], ['focus' => $id]),
        ];
    }
}
