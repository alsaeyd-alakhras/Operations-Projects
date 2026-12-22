<?php

namespace App\Services;

use App\Models\Record;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * المكان الوحيد لقواعد الانتقال بين صفحات السجل (خطة الدفعة الأولى 1.2 والافتراضان 1 و2).
 *
 * - دوال *Block: ترجع سبب المنع بالعربية، أو null إذا كان مسموحاً بحسب حالة السجل (بدون صلاحيات).
 * - apply(): تطبق حقول المسار القادمة من أي طلب على الموديل (بدون حفظ) وتفحص الصلاحيات والقواعد.
 * القيمة المرسلة كما هي (بدون تغيير فعلي) لا تُفحص ولا تُكتب، لأن نافذة التعديل ترسل كل حقولها.
 */
class RecordWorkflow
{
    public const REASON_ARCHIVED = 'الحالة في الأرشيف، استعدها أولاً';

    public const REASON_NEEDS_EXIT_FILE = 'ارفع ملف الخروج أولاً: لا تُحدد «تمت العملية» بدونه';

    public const REASON_DONE_LOCKS_DECISION = 'ألغِ «تمت» قبل تغيير قرار الإدارة';

    public const REASON_DONE_LOCKS_BRANCH_REPLY = 'لا يمكن تعديل رد المكتب بعد «تمت»';

    public const REASON_DECIDED_LOCKS_BRANCH_REPLY = 'لا يمكن تعديل رد المكتب بعد قرار الإدارة';

    public const REASON_BRANCH_LOCKED = 'لا يمكن تغيير الفرع بعد قرار الإدارة';

    public const REASON_BRANCH_CANNOT_BE_REMOVED = 'لا يمكن إزالة فرع الحالة، يمكنك تغييره فقط';

    public const REASON_REJECTION_NEEDS_REASON = 'سبب الرفض مطلوب';

    public const REASON_NO_DONE_PERMISSION = 'ليست لديك صلاحية «تمت العملية»';

    public const REASON_NEW_CANNOT_BE_DONE = 'لا تُضاف الحالة الجديدة بعلامة «تمت»';

    public const REASON_UNKNOWN_VALUE = 'قيمة غير معروفة';

    // ===== التزامن =====

    /**
     * يكتب على أحدث نسخة من السجل وصفها مقفل حتى نهاية الحفظ، فلا يتجاوز طلبان متزامنان القواعد
     * (رفض الإدارة مع «تمت»، أو موافقتها مع تغيير الفرع). كل حفظ لحقول المسار يمر من هنا.
     *
     * @template T
     *
     * @param  Closure(Record): T  $write
     * @return T
     */
    public static function withLock(Record $record, Closure $write): mixed
    {
        return DB::transaction(fn () => $write(Record::query()->lockForUpdate()->findOrFail($record->getKey())));
    }

    // ===== حالة السجل =====

    /** «تمت» بلا شرط على رد المكتب أو قرار الإدارة (قد يتبرع أحد بالمبلغ وتُجرى العملية قبلهما)؛ المؤرشفة تُستعاد أولاً. */
    public static function markDoneBlock(Record $record): ?string
    {
        return $record->isArchived() ? self::REASON_ARCHIVED : null;
    }

    public static function unmarkDoneBlock(Record $record): ?string
    {
        return match (true) {
            $record->isArchived() => self::REASON_ARCHIVED,
            $record->isPaid() => Record::PAID_LOCK_MESSAGE,
            default => null,
        };
    }

    public const REASON_DONE_CANNOT_CLOSE = 'ألغِ «تمت» قبل إغلاق الحالة';

    public const REASON_CLOSURE_NEEDS_REASON = 'سبب الإغلاق مطلوب';

    public const REASON_CLOSURE_NEEDS_NOTES = 'اكتب ملاحظة توضح السبب';

    /** الإغلاق لما انتهى دون تنفيذ من المشروع؛ المنفذة تكتمل بالقبض والصرف. */
    public static function closeBlock(Record $record): ?string
    {
        return match (true) {
            $record->isArchived() => self::REASON_ARCHIVED,
            $record->isDone() => self::REASON_DONE_CANNOT_CLOSE,
            default => null,
        };
    }

    /** إغلاق الحالة بسبب ويحفظ (الصلاحية يفحصها المتحكم: records.archived). @throws ValidationException */
    public function close(Record $record, ?string $reason, ?string $notes, User $user): Record
    {
        $this->block('closure_reason', self::closeBlock($record));
        if (blank($reason)) {
            $this->fail('closure_reason', self::REASON_CLOSURE_NEEDS_REASON);
        }
        if (! array_key_exists($reason, Record::CLOSURE_REASONS)) {
            $this->fail('closure_reason', self::REASON_UNKNOWN_VALUE);
        }
        if ($reason === Record::CLOSURE_OTHER && $this->text($notes) === '') {
            $this->fail('closure_notes', self::REASON_CLOSURE_NEEDS_NOTES);
        }
        $record->forceFill([
            'archived' => 1,
            'closure_reason' => $reason,
            'closure_notes' => $this->text($notes) === '' ? null : $this->text($notes),
            'closed_at' => now(),
            'closed_by' => $user->id,
        ])->save();

        return $record;
    }

    /** استعادة حالة مغلقة إلى صفحتها المحسوبة. */
    public function reopen(Record $record): Record
    {
        $record->forceFill(['archived' => 0, 'closure_reason' => null, 'closure_notes' => null, 'closed_at' => null, 'closed_by' => null])->save();

        return $record;
    }

    /**
     * هل تستطيع الإدارة اتخاذ القرار (موافقة أو رفض) أو تغييره أو سحبه؟
     * قرار الإدارة أعلى من المكتب: لا ينتظر رده، ولا يشترط أن يكون للحالة فرع.
     */
    public static function decisionBlock(Record $record): ?string
    {
        if ($record->isArchived()) {
            return self::REASON_ARCHIVED;
        }

        return $record->isDone() ? self::REASON_DONE_LOCKS_DECISION : null;
    }

    /** المكتب يعدّل «يستحق» وملاحظاته ما دام لا قرار إدارة، والحالة ليست «تمت» ولا مؤرشفة. */
    public static function branchReplyBlock(Record $record): ?string
    {
        return match (true) {
            $record->isArchived() => self::REASON_ARCHIVED,
            $record->managementDecision() !== null => self::REASON_DECIDED_LOCKS_BRANCH_REPLY,
            $record->isDone() => self::REASON_DONE_LOCKS_BRANCH_REPLY,
            default => null,
        };
    }

    public static function branchChangeBlock(Record $record): ?string
    {
        return $record->managementDecision() !== null ? self::REASON_BRANCH_LOCKED : null;
    }

    // ===== التطبيق =====

    /**
     * يطبق حقول المسار (Record::WORKFLOW_FIELDS) على الموديل بدون حفظ.
     * المرسل فقط يُعالج. ما لا يحق للمستخدم إرساله يُتجاهل: مستخدم الفرع «يستحق» وملاحظات الفرع فقط،
     * وغيره لا يكتبهما، وحقلا الإدارة بصلاحية records.management.
     * الترتيب: إلغاء «تمت» ← جهة الترشيح ← الفرع ← رد المكتب ← قرار الإدارة ← «تمت».
     * مرّر حقول المسار هنا فقط، ولا تعبئها على الموديل قبل ذلك.
     *
     * @throws ValidationException
     */
    public function apply(Record $record, array $input, User $user): Record
    {
        $input = array_intersect_key($input, array_flip($this->fieldsFor($user)));
        $done = array_key_exists('done', $input) ? (bool) $input['done'] : null;
        // نتحقق على نسخة حتى لا يبقى الموديل نصف معدّل إذا رُفض أحد الحقول
        $draft = clone $record;

        if ($done === false && $draft->isDone()) {
            $this->applyDone($draft, false, $user);
        }
        if (array_key_exists('nomination_source', $input)) {
            $this->applyNominationSource($draft, $input['nomination_source']);
        }
        if (array_key_exists('branch_id', $input)) {
            $this->applyBranch($draft, $input['branch_id'], $user);
        }
        if (array_key_exists('eligible', $input) || array_key_exists('branch_notes', $input)) {
            $this->applyBranchReply($draft, $input);
        }
        if (array_key_exists('management_status', $input) || array_key_exists('management_notes', $input)) {
            $this->applyManagement($draft, $input);
        }
        if ($done === true && ! $draft->isDone()) {
            $this->applyDone($draft, true, $user);
        }

        return $record->setRawAttributes($draft->getAttributes());
    }

    /** زر «تمت»: يطبق ويحفظ. @throws ValidationException */
    public function markDone(Record $record, User $user): Record
    {
        $this->assertMayToggleDone($user);
        $this->apply($record, ['done' => true], $user)->save();

        return $record;
    }

    /** إلغاء «تمت»: يطبق ويحفظ. @throws ValidationException */
    public function unmarkDone(Record $record, User $user): Record
    {
        $this->assertMayToggleDone($user);
        $this->apply($record, ['done' => false], $user)->save();

        return $record;
    }

    /**
     * سمات سجل جديد (إضافة أو استيراد): يبدأ في «جديد» بلا رد مكتب ولا قرار ولا «تمت»،
     * وجهة الترشيح سكرتاريا يافا إذا لم تُحدد.
     */
    public function newRecordAttributes(array $data): array
    {
        unset($data['eligible'], $data['branch_notes'], $data['management_status'], $data['management_notes']);
        $data['done'] = 0;
        if (blank($data['nomination_source'] ?? null)) {
            $data['nomination_source'] = Record::SOURCE_SECRETARIAT;
        }

        return $data;
    }

    /** يرفض صراحة محاولة إضافة سجل بعلامة «تمت». @throws ValidationException */
    public function assertNewRecordNotDone(array $data): void
    {
        if (! empty($data['done'])) {
            $this->fail('done', self::REASON_NEW_CANNOT_BE_DONE);
        }
    }

    // ===== ملخصات للواجهة =====

    /** يُضم لرد أي حفظ حتى تعرض الواجهة «انتقلت إلى (الصفحة)». $previousStage = null للسجل الجديد. */
    public static function saveSummary(Record $record, ?string $previousStage): array
    {
        $stage = $record->stage;

        return [
            'record_id' => $record->getKey(),
            'stage' => $stage,
            'stage_label' => Record::STAGES[$stage],
            'stage_url' => route(Record::STAGE_ROUTES[$stage]),
            'previous_stage' => $previousStage,
            'moved' => $previousStage !== null && $previousStage !== $stage,
        ];
    }

    /** ما يحق لهذا المستخدم على هذا السجل (صلاحية + حالة) مع سبب المنع، لتعطيل أزرار الجدول والنافذة. */
    public static function rowFlags(Record $record, User $user): array
    {
        $done = $record->isDone();
        $mayDone = ! $user->isBranchUser() && $user->can('done', Record::class);
        $mayDecide = $user->can('management', Record::class);
        $doneBlock = $done ? self::unmarkDoneBlock($record) : self::markDoneBlock($record);
        $decisionBlock = self::decisionBlock($record);

        return [
            'stage' => $record->stage,
            'stage_label' => $record->stage_label,
            'can_mark_done' => $mayDone && ! $done && $doneBlock === null,
            'can_unmark_done' => $mayDone && $done && $doneBlock === null,
            // سبب القفل قد يذكر الصرف، ومستخدم الفرع لا يرى منه شيئاً (ولا يملك «تمت» أصلاً)
            'done_block' => $user->isBranchUser() ? null : $doneBlock,
            'close_block' => self::closeBlock($record),
            'can_decide' => $mayDecide && $decisionBlock === null,
            'decision_block' => $decisionBlock,
            'can_reply' => $user->isBranchUser() && self::branchReplyBlock($record) === null,
            'reply_block' => self::branchReplyBlock($record),
            'branch_locked' => self::branchChangeBlock($record) !== null,
        ];
    }

    // ===== داخلي =====

    private function fieldsFor(User $user): array
    {
        $fields = $user->isBranchUser()
            ? ['eligible', 'branch_notes']
            : ['done', 'nomination_source', 'branch_id'];

        return $user->can('management', Record::class)
            ? array_merge($fields, ['management_status', 'management_notes'])
            : $fields;
    }

    /** «تمت» بصلاحية records.done ولغير مستخدمي الفروع. */
    private function assertMayToggleDone(User $user): void
    {
        if ($user->isBranchUser() || ! $user->can('done', Record::class)) {
            $this->fail('done', self::REASON_NO_DONE_PERMISSION);
        }
    }

    private function applyDone(Record $record, bool $done, User $user): void
    {
        $this->assertMayToggleDone($user);
        $this->block('done', $done ? self::markDoneBlock($record) : self::unmarkDoneBlock($record));
        // ملف الخروج إلزامي ويُرفع قبل «تمت»؛ زر «تمت» يبقى مفعلاً ليفتح نافذة الرفع
        if ($done && ! $record->hasFile('exit')) {
            $this->fail('done', self::REASON_NEEDS_EXIT_FILE);
        }
        $record->done = $done ? 1 : 0;
    }

    /** جهة الترشيح لا تُفرَّغ بعد تحديدها (وإلا صار السجل الجديد «قديماً» وتجاوز الموافقة). */
    private function applyNominationSource(Record $record, mixed $source): void
    {
        if (blank($source) || $source === $record->nomination_source) {
            return;
        }
        if (! array_key_exists($source, Record::NOMINATION_SOURCES)) {
            $this->fail('nomination_source', self::REASON_UNKNOWN_VALUE);
        }
        $record->nomination_source = $source;
    }

    /**
     * تغيير الفرع قبل قرار الإدارة يمسح رد المكتب السابق؛ بعد القرار الفرع مقفل.
     * الفرع لا يُزال بعد تحديده (وإلا صار السجل القديم «بلا فرع» وتجاوز المكتب والإدارة)، عدا المدير العام لتصحيح خطأ.
     */
    private function applyBranch(Record $record, mixed $branchId, User $user): void
    {
        $branchId = blank($branchId) ? null : (int) $branchId;
        $current = $record->hasBranch() ? (int) $record->branch_id : null;
        if ($branchId === $current) {
            return;
        }
        $this->block('branch_id', self::branchChangeBlock($record));
        if ($branchId === null && ! $user->super_admin) {
            $this->fail('branch_id', self::REASON_BRANCH_CANNOT_BE_REMOVED);
        }
        $record->branch_id = $branchId;
        $record->eligible = null;
        $record->branch_notes = null;
    }

    private function applyBranchReply(Record $record, array $input): void
    {
        $oldEligible = $record->eligible;
        $eligible = array_key_exists('eligible', $input)
            ? (blank($input['eligible']) ? null : (bool) $input['eligible'])
            : $oldEligible;
        $notes = array_key_exists('branch_notes', $input) ? $input['branch_notes'] : $record->branch_notes;

        $eligibleChanged = $eligible !== $oldEligible;
        $notesChanged = $this->text($notes) !== $this->text($record->branch_notes);
        if (! $eligibleChanged && ! $notesChanged) {
            return;
        }
        $field = $eligibleChanged ? 'eligible' : 'branch_notes';
        $this->block($field, self::branchReplyBlock($record));
        if ($eligible === false && $this->text($notes) === '') {
            $this->fail('branch_notes', self::REASON_REJECTION_NEEDS_REASON);
        }
        if ($eligibleChanged) {
            $record->eligible = $eligible;
        }
        if ($notesChanged) {
            $record->branch_notes = $notes;
        }
    }

    /** قرار الإدارة نهائي ويعلو على رد المكتب. «قيد الانتظار» والفراغ ليسا قراراً. */
    private function applyManagement(Record $record, array $input): void
    {
        $status = array_key_exists('management_status', $input)
            ? (blank($input['management_status']) ? null : $input['management_status'])
            : $record->management_status;
        $notes = array_key_exists('management_notes', $input) ? $input['management_notes'] : $record->management_notes;

        $statusChanged = (string) $status !== (string) $record->management_status;
        $notesChanged = $this->text($notes) !== $this->text($record->management_notes);
        if (! $statusChanged && ! $notesChanged) {
            return;
        }
        if ($statusChanged && $status !== null && ! array_key_exists($status, Record::MANAGEMENT_STATUSES)) {
            $this->fail('management_status', self::REASON_UNKNOWN_VALUE);
        }

        $old = $record->managementDecision();
        $new = in_array($status, Record::MANAGEMENT_DECISIONS, true) ? $status : null;
        if ($new !== $old) {
            $this->block('management_status', self::decisionBlock($record));
        }
        if ($new === 'rejected' && $this->text($notes) === '') {
            $this->fail('management_notes', self::REASON_REJECTION_NEEDS_REASON);
        }
        if ($statusChanged) {
            $record->management_status = $status;
        }
        if ($notesChanged) {
            $record->management_notes = $notes;
        }
    }

    /** مقارنة النصوص بدون فروق الأسطر والفراغات الطرفية التي يغيرها المتصفح. */
    private function text(?string $value): string
    {
        return trim(str_replace("\r\n", "\n", (string) $value));
    }

    private function block(string $field, ?string $reason): void
    {
        if ($reason !== null) {
            $this->fail($field, $reason);
        }
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
