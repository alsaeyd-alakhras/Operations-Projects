<?php

namespace Tests\Feature;

use App\Models\Record;
use App\Models\User;
use App\Services\RecordWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** خطة 1.2 والافتراضان 1 و2: قواعد الانتقال تُفرض في السيرفر على كل مسارات الكتابة. */
class RecordWorkflowTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const MANAGER = ['records.view', 'records.update', 'records.date', 'records.management'];

    private const OPERATOR = ['records.view', 'records.update', 'records.date', 'records.done'];

    // ===== ترتيب القرار =====

    public function test_management_waits_for_the_branch_reply(): void
    {
        $manager = $this->makeUser(self::MANAGER);
        $branchId = $this->branch()->id;

        foreach ([$this->makeRecord(['branch_id' => $branchId]), $this->fullRecord(['done' => 0, 'branch_id' => $branchId])] as $record) {
            foreach (['approved', 'rejected'] as $decision) {
                $payload = ['management_status' => $decision, 'management_notes' => 'سبب'];
                $this->decide($manager, $record, $payload)->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_WAITING_BRANCH]);
                $this->updateRecord($manager, $record, $this->formPayload($record, ['name' => 'اسم معدل'] + $payload))->assertStatus(422)->assertJsonValidationErrors('management_status');
                $this->assertRecordHas($record, ['management_status' => null, 'management_notes' => null]);
            }
            // الرفض لا يحفظ أي حقل آخر من نفس الطلب
            $this->assertNotSame('اسم معدل', $this->freshRecord($record)->name);

            // «قيد الانتظار» ليست قراراً
            $this->decide($manager, $record, ['management_status' => 'pending'])->assertOk()->assertJson(['stage' => 'new', 'moved' => false]);
        }
    }

    public function test_management_decides_after_the_reply_and_overrides_it(): void
    {
        $manager = $this->makeUser(self::MANAGER);
        $branchId = $this->branch()->id;

        $refused = $this->makeRecord(['branch_id' => $branchId, 'eligible' => false, 'branch_notes' => 'لا']);
        $this->decide($manager, $refused, ['management_status' => 'approved'])->assertOk()
            ->assertJson(['status' => 'approved', 'previous_stage' => 'rejected', 'stage' => 'nomination', 'stage_label' => 'الترشيح', 'moved' => true]);

        $accepted = $this->makeRecord(['branch_id' => $branchId, 'eligible' => true]);
        $this->updateRecord($manager, $accepted, $this->formPayload($accepted, ['management_status' => 'rejected', 'management_notes' => 'سبب']))
            ->assertOk()->assertJson(['previous_stage' => 'nomination', 'stage' => 'rejected', 'moved' => true]);

        // الإدارة تغير قرارها أو تسحبه
        $this->decide($manager, $accepted, ['management_status' => 'approved'])->assertOk()->assertJson(['stage' => 'nomination']);
        $this->decide($manager, $accepted, ['management_status' => ''])->assertOk()->assertJson(['stage' => 'nomination', 'status' => null]);
    }

    public function test_legacy_record_without_branch_is_decided_any_time_but_a_new_one_is_not(): void
    {
        $manager = $this->makeUser(self::MANAGER);

        $legacy = $this->fullRecord(['done' => 0]);
        $this->decide($manager, $legacy, ['management_status' => 'approved'])->assertOk();

        $new = $this->makeRecord();
        $this->decide($manager, $new, ['management_status' => 'approved'])
            ->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_NO_BRANCH]);
        $this->assertRecordHas($new, ['management_status' => null]);
    }

    public function test_a_branch_cannot_be_removed_to_skip_approval(): void
    {
        $record = $this->fullRecord(['done' => 0, 'branch_id' => $this->branch()->id]);
        $editor = $this->makeUser(['records.update', 'records.done']);

        try {
            app(RecordWorkflow::class)->apply($record, ['branch_id' => null, 'done' => true], $editor);
            $this->fail('expected the branch removal to be refused');
        } catch (ValidationException $e) {
            $this->assertSame([RecordWorkflow::REASON_BRANCH_CANNOT_BE_REMOVED], $e->errors()['branch_id']);
        }
        $this->assertNotNull($record->branch_id);

        app(RecordWorkflow::class)->apply($record, ['branch_id' => null], $this->makeSuperAdmin());
        $this->assertNull($record->branch_id);
    }

    public function test_archived_records_get_no_decision(): void
    {
        $record = $this->fullRecord(['done' => 0, 'archived' => 1]);

        $this->decide($this->makeSuperAdmin(), $record, ['management_status' => 'approved'])
            ->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_ARCHIVED]);
    }

    // ===== سبب الرفض =====

    public function test_management_rejection_requires_a_reason(): void
    {
        $manager = $this->makeUser(self::MANAGER);
        $record = $this->fullRecord(['done' => 0]);

        foreach ([['management_status' => 'rejected'], ['management_status' => 'rejected', 'management_notes' => '   ']] as $payload) {
            $this->decide($manager, $record, $payload)->assertStatus(422)->assertJsonValidationErrors('management_notes');
            $this->updateRecord($manager, $record, $this->formPayload($record, $payload))->assertStatus(422)->assertJsonValidationErrors('management_notes');
        }
        $this->assertRecordHas($record, ['management_status' => null]);

        $this->decide($manager, $record, ['management_status' => 'rejected', 'management_notes' => 'سبب'])->assertOk();
        $this->decide($manager, $record, ['management_notes' => ''])->assertStatus(422)->assertJsonValidationErrors('management_notes');
        $this->assertRecordHas($record, ['management_notes' => 'سبب']);

        // ملاحظة كتبت سابقاً تكفي سبباً
        $noted = $this->fullRecord(['done' => 0, 'management_notes' => 'ملاحظة سابقة']);
        $this->decide($manager, $noted, ['management_status' => 'rejected'])->assertOk();
    }

    public function test_branch_rejection_requires_a_reason_and_approval_does_not(): void
    {
        [$branchUser, $record] = $this->branchCase();

        $this->updateRecord($branchUser, $record, ['eligible' => '0'])->assertStatus(422)->assertJsonValidationErrors('branch_notes');
        $this->updateRecord($branchUser, $record, ['eligible' => '0', 'branch_notes' => ''])->assertStatus(422);
        $this->assertRecordHas($record, ['eligible' => null]);

        $this->updateRecord($branchUser, $record, ['eligible' => '0', 'branch_notes' => 'غير مستحق'])->assertOk()
            ->assertJson(['previous_stage' => 'new', 'stage' => 'rejected', 'moved' => true]);
        $this->updateRecord($branchUser, $record, ['branch_notes' => ''])->assertStatus(422);
        $this->updateRecord($branchUser, $record, ['eligible' => '1', 'branch_notes' => ''])->assertOk()->assertJson(['stage' => 'nomination']);
    }

    // ===== قفل رد المكتب =====

    public function test_branch_may_edit_only_while_undecided_not_done_and_not_archived(): void
    {
        foreach ([['management_status' => 'approved'], ['management_status' => 'rejected', 'management_notes' => 'سبب'], ['done' => 1], ['archived' => 1]] as $state) {
            // صلاحية الأرشيف ليصل الطلب إلى قاعدة «الحالة مؤرشفة» (بدونها 403: RecordReviewFixesTest)
            [$branchUser, $record] = $this->branchCase($state + ['eligible' => true, 'branch_notes' => 'رأي'], ['records.archive']);

            $this->updateRecord($branchUser, $record, ['eligible' => '0', 'branch_notes' => 'تغيير'])->assertStatus(422)->assertJsonValidationErrors('eligible');
            $this->updateRecord($branchUser, $record, ['branch_notes' => 'تغيير'])->assertStatus(422)->assertJsonValidationErrors('branch_notes');
            $this->updateRecord($branchUser, $record, ['eligible' => ''])->assertStatus(422);
            // إعادة إرسال نفس القيم (النافذة ترسلها دائماً) ليست تعديلاً
            $this->updateRecord($branchUser, $record, ['eligible' => '1', 'branch_notes' => 'رأي'])->assertOk()->assertJson(['moved' => false]);
            $this->assertRecordHas($record, ['eligible' => 1, 'branch_notes' => 'رأي']);
        }

        [$branchUser, $record] = $this->branchCase(['management_status' => 'pending']);
        $this->updateRecord($branchUser, $record, ['eligible' => '1'])->assertOk()->assertJson(['stage' => 'nomination']);
    }

    public function test_branch_user_cannot_change_stage_fields(): void
    {
        [$branchUser, $record] = $this->branchCase(['management_status' => 'approved'], ['records.done']);

        $this->updateRecord($branchUser, $record, ['done' => 1, 'branch_id' => '', 'management_status' => 'rejected', 'nomination_source' => 'institution'])->assertOk();
        $this->assertRecordHas($record, ['done' => 0, 'branch_id' => $branchUser->branch_id, 'management_status' => 'approved', 'nomination_source' => 'yafa_secretariat']);

        $this->expectException(ValidationException::class);
        app(RecordWorkflow::class)->markDone($record, $branchUser);
    }

    // ===== «تمت» =====

    public function test_done_needs_management_approval(): void
    {
        $operator = $this->makeUser(self::OPERATOR);
        $branchId = $this->branch()->id;
        // السجل الجديد بلا فرع لا يتجاوز الموافقة
        $this->assertFalse($this->makeRecord()->canBeMarkedDone());
        $blocked = [
            $this->makeRecord(['branch_id' => $branchId]),
            $this->makeRecord(['branch_id' => $branchId, 'eligible' => true]),
            $this->makeRecord(['branch_id' => $branchId, 'eligible' => true, 'management_status' => 'pending']),
            $this->makeRecord(['branch_id' => $branchId, 'management_status' => 'rejected', 'management_notes' => 'سبب']),
            // القديم الذي له فرع: نفس مسار الجديد
            $this->fullRecord(['done' => 0, 'branch_id' => $branchId, 'eligible' => true]),
            // القديم بلا فرع بعد رفض الإدارة: قرارها نهائي
            $this->fullRecord(['done' => 0, 'management_status' => 'rejected', 'management_notes' => 'سبب']),
        ];

        foreach ($blocked as $record) {
            $this->updateRecord($operator, $record, $this->formPayload($record, ['done' => 1]))->assertStatus(422)->assertJsonValidationErrors('done');
            $this->updateRecord($this->makeSuperAdmin(), $record, $this->formPayload($record, ['done' => 1]))->assertStatus(422);
            $this->assertRecordHas($record, ['done' => 0, 'done_at' => null, 'done_by' => null]);
            $this->assertFalse($this->freshRecord($record)->canBeMarkedDone());
        }

        foreach ([$this->makeRecord(['branch_id' => $branchId, 'eligible' => false, 'management_status' => 'approved']), $this->fullRecord(['done' => 0])] as $record) {
            $this->updateRecord($operator, $record, $this->formPayload($record, ['done' => 1]))->assertOk()->assertJson(['stage' => 'done', 'moved' => true]);
            $fresh = $this->freshRecord($record);
            $this->assertEquals(1, $fresh->done);
            $this->assertSame($operator->id, (int) $fresh->done_by);
            $this->assertNotNull($fresh->done_at);
        }
    }

    public function test_done_needs_its_ability_but_resending_it_unchanged_does_not(): void
    {
        $editor = $this->makeUser(['records.view', 'records.update', 'records.date']);
        $record = $this->fullRecord(['done' => 0]);

        $this->updateRecord($editor, $record, $this->requiredPayload(['done' => 1]))->assertStatus(422)->assertJsonValidationErrors(['done' => RecordWorkflow::REASON_NO_DONE_PERMISSION]);
        $this->updateRecord($editor, $record, $this->requiredPayload(['done' => 0]))->assertOk();

        $done = $this->fullRecord();
        $this->updateRecord($editor, $done, $this->requiredPayload(['done' => 0]))->assertStatus(422)->assertJsonValidationErrors('done');
        $this->updateRecord($editor, $done, $this->requiredPayload(['done' => 1]))->assertOk();
        $this->assertRecordHas($done, ['done' => 1, 'done_at' => null]);
    }

    public function test_done_can_be_undone_and_locks_the_management_decision(): void
    {
        $user = $this->makeUser([...self::OPERATOR, 'records.management']);
        $record = $this->makeRecord(['branch_id' => $this->branch()->id, 'eligible' => true, 'management_status' => 'approved']);
        $this->actingAs($user);
        app(RecordWorkflow::class)->markDone($record, $user);

        $this->decide($user, $record, ['management_status' => 'rejected', 'management_notes' => 'سبب'])
            ->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_DONE_LOCKS_DECISION]);
        $this->decide($user, $record, ['management_status' => ''])->assertStatus(422);
        // الملاحظة وحدها ليست قراراً
        $this->decide($user, $record, ['management_notes' => 'ملاحظة'])->assertOk();

        // إلغاء «تمت» وتغيير القرار في نفس الطلب
        $this->updateRecord($user, $record, $this->formPayload($record, ['done' => 0, 'management_status' => 'rejected', 'management_notes' => 'سبب']))
            ->assertOk()->assertJson(['previous_stage' => 'done', 'stage' => 'rejected']);
        $this->assertRecordHas($record, ['done' => 0, 'done_at' => null, 'done_by' => null, 'management_status' => 'rejected']);

        // الموافقة و«تمت» معاً
        $this->updateRecord($user, $record, $this->formPayload($record, ['done' => 1, 'management_status' => 'approved']))->assertOk()->assertJson(['stage' => 'done']);
        app(RecordWorkflow::class)->unmarkDone($this->freshRecord($record), $user);
        $this->assertSame('nomination', $this->freshRecord($record)->stage);
    }

    public function test_done_does_not_change_on_archived_records(): void
    {
        $user = $this->makeSuperAdmin();
        foreach ([0, 1] as $done) {
            $record = $this->fullRecord(['done' => $done, 'archived' => 1]);
            $this->updateRecord($user, $record, $this->requiredPayload(['done' => 1 - $done]))->assertStatus(422)->assertJsonValidationErrors(['done' => RecordWorkflow::REASON_ARCHIVED]);
            $this->assertRecordHas($record, ['done' => $done]);
        }
    }

    // ===== الفرع =====

    public function test_changing_the_branch_before_a_decision_clears_the_reply(): void
    {
        $user = $this->makeUser(self::MANAGER);
        [$first, $second] = [$this->branch()->id, $this->branch()->id];
        $record = $this->makeRecord(['branch_id' => $first, 'eligible' => true, 'branch_notes' => 'رأي', 'management_status' => 'pending']);

        $this->updateRecord($user, $record, $this->formPayload($record, ['branch_id' => (string) $first]))->assertOk();
        $this->assertRecordHas($record, ['eligible' => 1, 'branch_notes' => 'رأي']);

        $this->updateRecord($user, $record, $this->formPayload($record, ['branch_id' => $second]))->assertOk()->assertJson(['stage' => 'new']);
        $this->assertRecordHas($record, ['branch_id' => $second, 'eligible' => null, 'branch_notes' => null]);

        // تغيير الفرع مع قرار في نفس الطلب: الفرع الجديد لم يرد بعد
        $this->freshRecord($record)->forceFill(['eligible' => true])->saveQuietly();
        $this->updateRecord($user, $record, $this->formPayload($record, ['branch_id' => $first, 'management_status' => 'approved']))
            ->assertStatus(422)->assertJsonValidationErrors(['management_status' => RecordWorkflow::REASON_WAITING_BRANCH]);
        $this->assertRecordHas($record, ['branch_id' => $second, 'eligible' => 1, 'management_status' => 'pending']);
    }

    public function test_the_branch_is_locked_after_a_decision(): void
    {
        $user = $this->makeSuperAdmin();
        $branchId = $this->branch()->id;
        $records = [
            $this->makeRecord(['branch_id' => $branchId, 'eligible' => true, 'management_status' => 'approved']),
            $this->makeRecord(['branch_id' => $branchId, 'management_status' => 'rejected', 'management_notes' => 'سبب']),
            // القديم بلا فرع الذي قررت فيه الإدارة: لا يُسند له فرع
            $this->fullRecord(['done' => 0, 'management_status' => 'approved']),
        ];

        foreach ($records as $record) {
            // السجل الجديد لا يُرسل بلا فرع (إجباري في النموذج)؛ منع الإزالة نفسه مفحوص في الخدمة أعلاه
            $targets = $record->branch_id ? [$this->branch()->id] : [$this->branch()->id, $this->branch()->id];
            foreach ($targets as $target) {
                $this->updateRecord($user, $record, $this->formPayload($record, ['branch_id' => $target]))
                    ->assertStatus(422)->assertJsonValidationErrors(['branch_id' => RecordWorkflow::REASON_BRANCH_LOCKED]);
            }
            $this->assertRecordHas($record, ['branch_id' => $record->branch_id]);
            $this->updateRecord($user, $record, $this->formPayload($record, ['branch_id' => $record->branch_id ?? '']))->assertOk();
        }
    }

    // ===== السجل الجديد =====

    public function test_a_new_record_starts_in_new_with_a_source_and_cannot_be_added_as_done(): void
    {
        $admin = $this->makeSuperAdmin();

        $this->ajaxAs($admin)->post(route('records.store'), $this->strictPayload(['name' => 'تمت مباشرة', 'done' => 1]))
            ->assertStatus(422)->assertJsonValidationErrors(['done' => RecordWorkflow::REASON_NEW_CANNOT_BE_DONE]);
        $this->assertDatabaseMissing('records', ['name' => 'تمت مباشرة']);

        $this->ajaxAs($admin)->post(route('records.store'), $this->strictPayload(['name' => 'جديد', 'done' => 0, 'eligible' => 1, 'management_status' => 'approved']))
            ->assertOk()->assertJson(['stage' => 'new', 'previous_stage' => null, 'moved' => false]);
        $record = Record::where('name', 'جديد')->firstOrFail();
        $this->assertSame('yafa_secretariat', $record->nomination_source);
        $this->assertNull($record->eligible);
        $this->assertNull($record->management_status);
        $this->assertFalse($record->isLegacy());
    }

    public function test_a_new_record_cannot_skip_approval_by_clearing_its_branch_or_source(): void
    {
        $user = $this->makeUser([...self::OPERATOR, 'records.management']);
        $record = $this->makeRecord(['branch_id' => $this->branch()->id]);
        $workflow = app(RecordWorkflow::class);

        // عبر الخدمة مباشرة، حتى لا تتعلق النتيجة بقواعد إجبار النموذج
        try {
            $workflow->apply($record, ['branch_id' => null, 'nomination_source' => null, 'done' => 1], $user);
            $this->fail('يجب رفض «تمت»');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('branch_id', $exception->errors());
        }
        $this->assertSame($record->getOriginal('branch_id'), $record->branch_id, 'الرفض لا يترك الموديل نصف معدّل');

        // حتى المدير العام الذي يحق له تصحيح الفرع لا يجعل السجل الجديد يتجاوز الموافقة
        $admin = $this->makeSuperAdmin();
        $this->actingAs($admin);
        $workflow->apply($record, ['branch_id' => null, 'nomination_source' => null], $admin)->save();
        $this->actingAs($user);
        $this->assertRecordHas($record, ['branch_id' => null, 'nomination_source' => 'yafa_secretariat', 'done' => 0]);
        $this->assertFalse($this->freshRecord($record)->canBeMarkedDone());
        $this->decide($user, $record, ['management_status' => 'approved'])->assertStatus(422);
    }

    public function test_legacy_record_stays_legacy_after_an_ordinary_edit(): void
    {
        $record = $this->fullRecord();

        $this->updateRecord($this->makeSuperAdmin(), $record, $this->requiredPayload(['nomination_source' => '']))->assertOk()->assertJson(['stage' => 'done', 'moved' => false]);

        $this->assertRecordHas($record, ['nomination_source' => null, 'done_at' => null]);
    }

    public function test_row_flags_combine_state_and_permission(): void
    {
        $record = $this->makeRecord(['branch_id' => $this->branch()->id]);
        $manager = $this->makeUser(['records.management', 'records.done']);

        $flags = RecordWorkflow::rowFlags($record, $manager);
        $this->assertFalse($flags['can_decide']);
        $this->assertSame(RecordWorkflow::REASON_WAITING_BRANCH, $flags['decision_block']);
        $this->assertFalse($flags['can_mark_done']);

        $record->forceFill(['eligible' => true, 'management_status' => 'approved'])->saveQuietly();
        $flags = RecordWorkflow::rowFlags($record, $manager);
        $this->assertTrue($flags['can_decide']);
        $this->assertTrue($flags['can_mark_done']);
        $this->assertTrue($flags['branch_locked']);
        $this->assertFalse(RecordWorkflow::rowFlags($record, $this->makeUser())['can_mark_done']);
    }

    // ===== أدوات =====

    /** @return array{0: User, 1: Record} */
    private function branchCase(array $state = [], array $abilities = []): array
    {
        $branch = $this->branch();
        $user = $this->makeUser(['records.view', 'records.update', ...$abilities], ['branch_id' => $branch->id]);

        return [$user, $this->makeRecord($state + ['branch_id' => $branch->id])];
    }

    private function decide(User $user, Record $record, array $data): TestResponse
    {
        return $this->ajaxAs($user)->post(route('records.management', $record->id), $data);
    }
}
