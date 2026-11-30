<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Services\RecordWorkflow;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** إجراءات الانتقال بين الصفحات: قرار الإدارة، «تمت»، الأرشفة. القواعد كلها في RecordWorkflow. */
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
        if ($request->input('management_status') === '') {
            $request->merge(['management_status' => null]);
        }
        // validate يرجع الحقول المرسلة فقط: غير المرسل لا يُمسح
        $data = $request->validate([
            'management_status' => ['nullable', Rule::in(array_keys(Record::MANAGEMENT_STATUSES))],
            'management_notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $previousStage = $record->stage;
        $this->workflow->apply($record, $data, $request->user())->save();

        return response()->json([
            'status' => $record->management_status,
            'status_label' => $record->management_status_label,
            'notes' => $record->management_notes,
        ] + RecordWorkflow::saveSummary($record, $previousStage));
    }

    /** زر «تمت»: لم يُنفذ بعد (القاعدة جاهزة في RecordWorkflow::markDone). */
    public function markDone(Record $record)
    {
        abort(501);
    }

    /** إلغاء «تمت»: لم يُنفذ بعد (القاعدة جاهزة في RecordWorkflow::unmarkDone). */
    public function unmarkDone(Record $record)
    {
        abort(501);
    }

    public function archivedRow(Request $request)
    {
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
}
