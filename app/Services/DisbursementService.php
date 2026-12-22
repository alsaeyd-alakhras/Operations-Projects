<?php

namespace App\Services;

use App\Models\Disbursement;
use App\Models\Doctor;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * صرف حصة الطبيب (خطة الدفعة الثالثة 4.2 و4.3). حصة التخدير خارج الصرف.
 * الشرط: «تم التنفيذ»، غير مغلقة، غير مصروفة، وحصة الطبيب أكبر من صفر، وقد قبض مشروع الممول المال (دفع المشروع).
 */
class DisbursementService
{
    public const REASON_CLOSED = 'في الأرشيف';

    public const REASON_NOT_DONE = 'غير منفذة';

    public const REASON_PAID = 'مصروفة سابقاً';

    public const REASON_NO_SHARE = 'بلا حصة للطبيب';

    public const REASON_NOT_FUNDED = 'لم يُقبض مال الممول';

    public const REASON_CHANGED = 'تغيرت الحالات منذ المعاينة، أعد المعاينة قبل التأكيد';

    /** الصرف وإلغاؤه: لغير الفروع، بصلاحيتي الصرف والأمور المالية، ومع رؤية عمود حصة الطبيب. */
    public static function userMayDisburse(User $user): bool
    {
        if ($user->isBranchUser() || ! $user->can('view', Record::class) || ! $user->can('disburse', Record::class) || ! $user->can('financial', Record::class)) {
            return false;
        }
        $allowed = $user->allowedRecordColumns();

        return $allowed === null || in_array('doctor_share', $allowed, true);
    }

    /** سبب استبعاد الحالة من الصرف، أو null إن كانت مستحقة. */
    public static function blockReason(Record $record): ?string
    {
        return match (true) {
            $record->isArchived() => self::REASON_CLOSED,
            ! $record->isDone() => self::REASON_NOT_DONE,
            $record->isPaid() => self::REASON_PAID,
            (int) $record->doctor_share <= 0 => self::REASON_NO_SHARE,
            ! $record->isFunded() => self::REASON_NOT_FUNDED,
            default => null,
        };
    }

    /**
     * ملخص ما سيُصرف من مجموعة حالات.
     *
     * @return array{eligible: Collection, excluded: Collection, by_doctor: array, count: int, total: int, signature: string}
     */
    public function plan(Collection $records): array
    {
        [$eligible, $excluded] = $records->partition(fn (Record $record) => self::blockReason($record) === null);
        $eligible = $eligible->values();
        $lookup = Doctor::lookup();
        $byDoctor = $eligible
            // «د. سامي» و«سامي» طبيب واحد ولو لم يكن في قائمة الأطباء
            ->groupBy(fn (Record $record) => Doctor::normalize(Doctor::canonicalName($record->doctor, $lookup)))
            ->map(fn (Collection $group) => [
                'doctor' => Doctor::cleanName(Doctor::canonicalName($group->first()->doctor, $lookup)) ?: 'بدون طبيب',
                'count' => $group->count(),
                'total' => $this->total($group),
            ])
            ->sortByDesc('total')
            ->values()
            ->all();

        return [
            'eligible' => $eligible,
            'excluded' => $excluded->values(),
            'by_doctor' => $byDoctor,
            'count' => $eligible->count(),
            'total' => $this->total($eligible),
            'signature' => $this->signature($eligible),
        ];
    }

    /**
     * يسجل دفعة صرف للحالات المعاينة. الأهلية تُفحص من جديد وصفوفها مقفلة، وأي اختلاف عن المعاينة يرفض الدفعة كلها.
     *
     * @param  array<int, int>  $ids
     *
     * @throws ValidationException
     */
    public function pay(array $ids, int $expectedCount, int $expectedTotal, ?string $signature, string $paidOn, ?string $notes, User $user): Disbursement
    {
        return DB::transaction(function () use ($ids, $expectedCount, $expectedTotal, $signature, $paidOn, $notes, $user) {
            $records = Record::query()->whereIn('records.id', $ids)->orderBy('records.id')->lockForUpdate()->get();
            $eligible = $records->filter(fn (Record $record) => self::blockReason($record) === null)->values();
            $total = $this->total($eligible);

            if ($eligible->isEmpty() || $eligible->count() !== $expectedCount || $total !== $expectedTotal
                || ($signature !== null && $signature !== $this->signature($eligible))) {
                throw ValidationException::withMessages(['disbursement' => self::REASON_CHANGED]);
            }

            $batch = Disbursement::create([
                'paid_on' => $paidOn,
                'cases_count' => $eligible->count(),
                'total' => $total,
                'notes' => blank($notes) ? null : trim($notes),
                'user_id' => $user->id,
                'user_name' => $user->name,
            ]);
            // تحديث جماعي دون أحداث الموديل: سجل أحداث واحد للدفعة لا لكل حالة
            Record::query()->whereIn('records.id', $eligible->modelKeys())->update([
                'disbursement_id' => $batch->id,
                'paid_amount' => DB::raw('doctor_share'),
            ]);
            $this->log($user, 'create', 'تسجيل دفعة صرف رقم '.$batch->id.': عدد الحالات '.$batch->cases_count.' بمجموع '.number_format($total));

            return $batch;
        });
    }

    /** إلغاء دفعة كاملة: تعود حالاتها «بانتظار الصرف» وتُحذف الدفعة، ويبقى أثرها في سجل الأحداث. */
    public function cancel(Disbursement $disbursement, User $user): void
    {
        DB::transaction(function () use ($disbursement, $user) {
            $batch = Disbursement::query()->lockForUpdate()->findOrFail($disbursement->id);
            Record::query()->where('records.disbursement_id', $batch->id)->update(['disbursement_id' => null, 'paid_amount' => null]);
            $batch->delete();
            $this->log($user, 'delete', 'إلغاء دفعة صرف رقم '.$batch->id.' بتاريخ '.$batch->paid_on->format('Y-m-d').': عدد الحالات '.$batch->cases_count.' بمجموع '.number_format($batch->total));
        });
    }

    private function total(Collection $records): int
    {
        return (int) $records->sum(fn (Record $record) => (int) $record->doctor_share);
    }

    /** بصمة (الحالة، الحصة، الطبيب): تكشف تغيراً لا يظهر في العدد والمجموع. */
    private function signature(Collection $records): string
    {
        return sha1($records->sortBy('id')->map(fn (Record $record) => $record->id.':'.(int) $record->doctor_share.':'.$record->doctor)->implode('|'));
    }

    private function log(User $user, string $type, string $message): void
    {
        Logs::create(['type' => $type, 'message' => $message, 'user_id' => $user->id, 'user_name' => $user->name]);
    }
}
