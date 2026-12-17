<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Services\RecordWorkflow;
use Closure;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** إجراءات الانتقال بين الصفحات: قرار الإدارة، «تمت»، الإغلاق والاستعادة. القواعد كلها في RecordWorkflow. */
class RecordStageController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public function __construct(private readonly RecordWorkflow $workflow)
    {
    }

    /**
     * تحديث حالة موافقة الإدارة وملاحظاتها.
     */
    public function management(Request $request, Record $record)
    {
        $this->authorize('management', Record::class);
        $this->authorizeArchive((int) $record->archived);
        if ($request->input('management_status') === '') {
            $request->merge(['management_status' => null]);
        }
        // validate يرجع الحقول المرسلة فقط: غير المرسل لا يُمسح
        $data = $request->validate([
            'management_status' => ['nullable', Rule::in(array_keys(Record::MANAGEMENT_STATUSES))],
            'management_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        [$record, $previousStage] = $this->write($record, fn (Record $locked) => $this->workflow->apply($locked, $data, $request->user())->save());

        return response()->json([
            'status' => $record->management_status,
            'status_label' => $record->management_status_label,
            'notes' => $record->management_notes,
        ] + RecordWorkflow::saveSummary($record, $previousStage));
    }

    /** زر «تمت»: الحالة تنتقل إلى «تم التنفيذ». */
    public function markDone(Request $request, Record $record)
    {
        $this->authorizeDone($request);
        [$record, $previousStage] = $this->write($record, fn (Record $locked) => $this->workflow->markDone($locked, $request->user()));

        return $this->doneResponse('تم تحديد «تمت العملية»', $record, $previousStage);
    }

    /** إلغاء «تمت»: الحالة ترجع إلى صفحتها المحسوبة. */
    public function unmarkDone(Request $request, Record $record)
    {
        $this->authorizeDone($request);
        [$record, $previousStage] = $this->write($record, fn (Record $locked) => $this->workflow->unmarkDone($locked, $request->user()));

        return $this->doneResponse('تم إلغاء «تمت العملية»', $record, $previousStage);
    }

    /** «إغلاق الحالة» بسبب (type=archived)، و«استعادة» المغلقة (type=restore). */
    public function archivedRow(Request $request)
    {
        $this->authorize('archived', Record::class);
        $this->denyBranchUser($request);
        if (! $request->ajax()) {
            return;
        }
        $data = $request->validate([
            'type' => ['required', Rule::in(['archived', 'restore'])],
            'reason' => ['nullable', 'string'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], ['notes.max' => 'الملاحظة أطول من المسموح']);

        [$record, $previousStage] = $this->write(Record::findOrFail($request->id), function (Record $locked) use ($data, $request) {
            if ($data['type'] === 'archived') {
                $this->workflow->close($locked, $data['reason'] ?? null, $data['notes'] ?? null, $request->user());
            } elseif ($locked->isArchived()) {
                $this->workflow->reopen($locked);
            }
        });

        // لا ترجع أي بيانات من السجل: رقمه وحالة إغلاقه والصفحة التي انتقل إليها
        return response()->json($record->only(['id', 'archived']) + RecordWorkflow::saveSummary($record, $previousStage));
    }

    /** حفظ على السجل وصفه مقفل. يرجع [السجل بعد الحفظ، صفحته قبله]. */
    private function write(Record $record, Closure $save): array
    {
        return RecordWorkflow::withLock($record, function (Record $locked) use ($save) {
            $previousStage = $locked->stage;
            $save($locked);

            return [$locked, $previousStage];
        });
    }

    /** «تمت» وإلغاؤها: بصلاحيتها، لغير الفروع، ولمن عمود «تمت» مسموح في ملف أعمدته. */
    private function authorizeDone(Request $request): void
    {
        $this->authorize('done', Record::class);
        $this->denyBranchUser($request);
        abort_unless($this->columnAllowed('done'), 403);
    }

    private function doneResponse(string $message, Record $record, string $previousStage)
    {
        return response()->json(['message' => $message, 'done' => $record->isDone()] + RecordWorkflow::saveSummary($record, $previousStage));
    }
}
