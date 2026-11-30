<?php

namespace App\Observers;

use App\Models\Logs;
use App\Models\Record;
use Illuminate\Support\Facades\Auth;

class RecordObserver
{
    /**
     * Handle the Record "created" event.
     */
    public function created(Record $record): void
    {
        Logs::create([
            'type' => 'create',
            // عمود الرسالة 255 حرفاً
            'message' => mb_substr('تم أضافة مريض جديد : ' . $record->name, 0, 255),
            'user_id' => Auth::user()->id,
            'user_name' => Auth::user()->name,
        ]);
    }

    /**
     * Handle the Record "updated" event.
     */
    public function updated(Record $record): void
    {
        Logs::create([
            'type' => 'update',
            // عمود الرسالة 255 حرفاً
            'message' => mb_substr($this->updateMessage($record), 0, 255),
            'user_id' => Auth::user()->id,
            'user_name' => Auth::user()->name,
        ]);
    }

    /** رسالة الحدث: «تمت» وإلغاؤها وتغيير قرار الإدارة تُذكر صراحة، منفردة أو مع تعديل آخر. */
    private function updateMessage(Record $record): string
    {
        $changes = array_values(array_diff(array_keys($record->getChanges()), ['updated_at']));
        $only = fn (array $fields) => ! empty($changes) && empty(array_diff($changes, $fields));

        if ($only(['consent_path', 'consent_name', 'consent_uploaded_at', 'consent_uploaded_by'])) {
            return 'تم رفع ملف إقرار لمريض : '.$record->name;
        }

        $events = [];
        if (in_array('done', $changes, true)) {
            $events[] = $record->isDone() ? 'تحديد «تمت العملية»' : 'إلغاء «تمت العملية»';
        }
        if (in_array('management_status', $changes, true)) {
            $old = Record::MANAGEMENT_STATUSES[$record->getOriginal('management_status') ?? ''] ?? 'لم يحدد';
            $events[] = 'تغيير قرار الإدارة من «'.$old.'» إلى «'.$record->management_status_label.'»';
        }

        if ($only(['eligible', 'branch_notes'])) {
            return 'تم تحديث استحقاق/ملاحظات الفرع لمريض';
        }
        if ($events && $only(['done', 'done_at', 'done_by', 'management_status', 'management_notes'])) {
            return implode(' و', $events).' لمريض : '.$record->name;
        }
        if ($only(['management_status', 'management_notes'])) {
            return 'تم تحديث موافقة الإدارة لمريض : '.$record->name;
        }
        $message = 'تم  تعديل بيانات مريض : '.$record->name;

        return $events ? $message.' ('.implode('، ', $events).')' : $message;
    }

    /**
     * Handle the Record "deleted" event.
     */
    public function deleted(Record $record): void
    {
        //
    }

    /**
     * Handle the Record "restored" event.
     */
    public function restored(Record $record): void
    {
        //
    }

    /**
     * Handle the Record "force deleted" event.
     */
    public function forceDeleted(Record $record): void
    {
        //
    }
}
