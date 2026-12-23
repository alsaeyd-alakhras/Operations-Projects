<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\Disbursement;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Services\DisbursementService;
use App\Services\RecordWorkflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use Tests\TestCase;

/** خطة الدفعة الثالثة 4: صرف الأطباء ودفعاته وأقفاله وتبويب «مكتملة». */
class DisbursementTest extends TestCase
{
    use DatabaseTransactions;

    private User $payer;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('records')->delete();
        DB::table('financiers')->delete();
        DB::table('disbursements')->delete();
        $this->payer = $this->makeUser(['records.view', 'records.disburse', 'records.financial', 'records.update', 'records.done', 'records.delete']);
    }

    public function test_preview_lists_eligible_cases_and_excludes_the_rest_with_reasons(): void
    {
        $a = $this->done(['doctor' => 'سامي', 'doctor_share' => 100, 'financier_number' => '5']);
        $b = $this->done(['doctor' => 'د. سامي', 'doctor_share' => 50, 'financier_number' => '5']);
        $c = $this->done(['doctor' => 'منى', 'doctor_share' => 70, 'financier_number' => '6']);
        $noShare = $this->done(['doctor_share' => 0]);
        $notDone = $this->makeRecord(['done' => false, 'doctor_share' => 10]);
        $closed = $this->makeRecord(['done' => false, 'archived' => 1, 'doctor_share' => 10]);
        $paid = $this->done(['doctor_share' => 10]);
        $this->pay([$paid])->assertOk();
        // ممول الحالة c لم يقبض المال بعد
        $this->financier('6', 0);

        $json = $this->actingAs($this->payer)->postJson(route('disbursements.preview'), ['mode' => 'ids', 'ids' => $this->ids([$a, $b, $c, $noShare, $notDone, $closed, $paid])])
            ->assertOk()->json();

        $this->assertSame([2, 150], [$json['count'], $json['total']]);
        $this->assertArrayNotHasKey('unfunded', $json);
        $this->assertEquals([['doctor' => 'سامي', 'count' => 2, 'total' => 150]], $json['by_doctor']);
        // المغلقة محجوبة عمن لا يملك records.archive
        $reasons = array_column($json['excluded'], 'reason', 'id');
        ksort($reasons);
        $this->assertSame([$c->id => DisbursementService::REASON_NOT_FUNDED, $noShare->id => 'بلا حصة للطبيب', $notDone->id => 'غير منفذة', $paid->id => 'مصروفة سابقاً'], $reasons);
    }

    public function test_payment_stores_the_share_and_writes_one_log_row_for_the_batch(): void
    {
        $a = $this->done(['doctor_share' => 100]);
        $b = $this->done(['doctor_share' => 40]);
        $logs = Logs::count();

        $response = $this->pay([$a, $b], ['notes' => 'كشف أول'])->assertOk();

        $batch = Disbursement::findOrFail($response->json('id'));
        $this->assertSame([2, 140, 'كشف أول', $this->payer->id], [$batch->cases_count, $batch->total, $batch->notes, (int) $batch->user_id]);
        $this->assertSame([100, 40], [$this->freshRecord($a)->paid_amount, $this->freshRecord($b)->paid_amount]);
        $this->assertSame($batch->id, (int) $this->freshRecord($a)->disbursement_id);
        $this->assertSame($logs + 1, Logs::count());
        // الدفع مرة ثانية لا يمر
        $this->pay([$a, $b])->assertStatus(422);
        $this->assertSame(1, Disbursement::count());
    }

    public function test_confirmation_is_rejected_when_the_previewed_set_changed(): void
    {
        $a = $this->done(['doctor_share' => 100]);
        $b = $this->done(['doctor_share' => 40]);
        $preview = $this->actingAs($this->payer)->postJson(route('disbursements.preview'), ['mode' => 'ids', 'ids' => $this->ids([$a, $b])])->json();
        $confirm = fn (array $data = []) => $this->actingAs($this->payer)->postJson(route('disbursements.store'), $data + [
            'ids' => $this->ids([$a, $b]), 'expected_count' => 2, 'expected_total' => 140, 'signature' => $preview['signature'], 'paid_on' => now()->format('Y-m-d'),
        ]);

        $confirm(['expected_count' => 3])->assertStatus(422);
        $confirm(['expected_total' => 141])->assertStatus(422);
        // المجموع والعدد كما هما لكن الحصتين تبادلتا
        DB::table('records')->where('id', $a->id)->update(['doctor_share' => 40]);
        DB::table('records')->where('id', $b->id)->update(['doctor_share' => 100]);
        $confirm()->assertStatus(422)->assertJsonValidationErrors('disbursement');
        $this->assertSame(0, Disbursement::count());
        $confirm(['signature' => null])->assertOk();
    }

    public function test_all_matching_filter_equals_the_table_count_and_payment_chips_narrow_it(): void
    {
        config(['records.default_from_year' => 2026]);
        $this->done(['financier_number' => '5', 'doctor_share' => 10, 'date' => '2026-03-01']);
        $old = $this->done(['financier_number' => '5', 'doctor_share' => 20, 'date' => '2020-03-01']);
        $recentOther = $this->done(['financier_number' => '7', 'doctor_share' => 30, 'date' => '2026-04-01']);
        $this->actingAs($this->payer);

        $filtered = ['year' => 'recent', 'filters' => json_encode(['financier_number' => ['values' => ['5']]]), 'stage' => 'done'];
        foreach ([[['year' => 'recent'], 2], [$filtered, 2]] as [$params, $count]) {
            $table = $this->getJson(route('records.done', $params + ['draw' => 1, 'start' => 0, 'length' => 100]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
            $preview = $this->postJson(route('disbursements.preview'), $params + ['mode' => 'filter'])->assertOk()->json();
            $this->assertSame([$count, $count], [$table['recordsFiltered'], $preview['matched']]);
        }

        // المصروفة والمقبوضة تنتقل إلى «مكتملة» فتخرج من شرائح «تم التنفيذ»
        $this->pay([$recentOther])->assertOk();
        $notReceived = $this->done(['financier_number' => '8', 'doctor_share' => 5, 'date' => '2026-05-01']);
        $this->financier('8', 0);
        $this->actingAs($this->payer)->postJson(route('disbursements.counts'), ['year' => 'all'])->assertOk()
            ->assertExactJson(['counts' => ['all' => 3, 'unfunded' => 1, 'ready' => 2]]);
        $preview = $this->postJson(route('disbursements.preview'), ['mode' => 'filter', 'year' => 'all', 'payment' => 'ready'])->json();
        $this->assertSame([2, 30], [$preview['matched'], $preview['total']]);
        $this->assertContains($old->id, array_column($preview['cases'], 'id'));
        $unfunded = $this->postJson(route('disbursements.preview'), ['mode' => 'filter', 'year' => 'all', 'payment' => 'unfunded'])->json();
        $this->assertSame([0, 1], [$unfunded['count'], $unfunded['matched']]);
        $this->assertSame([$notReceived->id => DisbursementService::REASON_NOT_FUNDED], array_column($unfunded['excluded'], 'reason', 'id'));
    }

    public function test_pasted_patient_ids_report_found_missing_and_not_eligible(): void
    {
        $a = $this->done(['patient_ID' => '012345678', 'doctor_share' => 10]);
        $this->done(['patient_ID' => '900000001', 'doctor_share' => 20]);
        $this->done(['patient_ID' => '900000001', 'doctor_share' => 30]);
        $this->makeRecord(['patient_ID' => '900000002', 'done' => false]);
        $this->makeRecord(['patient_ID' => '900000003', 'archived' => 1, 'name' => 'اسم مغلق']);

        // صفر أول سقط في Excel، وأرقام عربية، وترقيم قصير يُتجاهل
        $json = $this->actingAs($this->payer)->postJson(route('disbursements.preview'), ['mode' => 'patients', 'patients' => "1\t12345678\n٩٠٠٠٠٠٠٠١\n900000002, 900000003\n999999999"])
            ->assertOk()->json();

        $this->assertSame([3, 60], [$json['count'], $json['total']]);
        $this->assertContains($a->id, array_column($json['cases'], 'id'));
        $this->assertSame(['999999999'], $json['not_found']);
        $this->assertSame(['900000001'], $json['multiple']);
        $this->assertEqualsCanonicalizing(['غير منفذة', 'في الأرشيف'], array_column($json['excluded'], 'reason'));
        $this->assertStringNotContainsString('اسم مغلق', json_encode($json, JSON_UNESCAPED_UNICODE));
    }

    public function test_only_non_branch_users_with_disburse_and_financial_may_use_it(): void
    {
        $record = $this->done(['doctor_share' => 10]);
        $batch = Disbursement::create(['paid_on' => now(), 'cases_count' => 0, 'total' => 0]);
        $abilities = ['records.view', 'records.disburse', 'records.financial'];
        $restricted = ColumnProfile::create(['name' => 'بلا حصة '.uniqid(), 'columns' => ['done', 'doctor'], 'restricted' => true]);
        $denied = [
            'no_disburse' => $this->makeUser(['records.view', 'records.financial']),
            'no_financial' => $this->makeUser(['records.view', 'records.disburse']),
            'branch' => $this->makeUser($abilities, ['branch_id' => Branch::create(['name' => 'فرع '.uniqid()])->id]),
            'columns' => $this->makeUser($abilities, ['column_profile_id' => $restricted->id]),
        ];

        foreach ($denied as $user) {
            $this->actingAs($user);
            $this->postJson(route('disbursements.preview'), ['mode' => 'ids', 'ids' => (string) $record->id])->assertForbidden();
            $this->postJson(route('disbursements.store'), ['ids' => (string) $record->id, 'expected_count' => 1, 'expected_total' => 10, 'paid_on' => now()->format('Y-m-d')])->assertForbidden();
            $this->get(route('disbursements.index'))->assertForbidden();
            $this->get(route('disbursements.show', $batch))->assertForbidden();
            $this->delete(route('disbursements.destroy', $batch))->assertForbidden();
        }
        $this->assertNull($this->freshRecord($record)->disbursement_id);

        // مستخدم الفرع لا يرى الشرائح ولا أعدادها
        $this->actingAs($denied['branch'])->postJson(route('disbursements.counts'))->assertForbidden();
        $this->get(route('records.done'))->assertOk()->assertDontSee('rec-payout')->assertDontSee('disbursements.js');
        // غير الفرع بلا صرف يرى الشرائح دون أزرار الصرف
        $this->actingAs($denied['no_disburse'])->get(route('records.done'))->assertOk()->assertSee('rec-payout__chip')->assertDontSee('payoutModal');
        $this->actingAs($this->payer)->get(route('records.done'))->assertOk()->assertSee('payoutModal')->assertSee(route('disbursements.index'));
    }

    public function test_a_paid_case_is_locked_until_the_batch_is_cancelled(): void
    {
        $branch = Branch::create(['name' => 'فرع '.uniqid()]);
        $record = $this->done(['doctor_share' => 10, 'amount' => 500, 'branch_id' => $branch->id, 'patient_ID' => '900000009', 'phone_number1' => '0590000000']);
        $this->pay([$record])->assertOk();
        $this->actingAs($this->payer);

        $this->putJson(route('records.update', $record->id), ['amount' => 900])->assertStatus(422)->assertJsonValidationErrors(['amount' => Record::PAID_LOCK_MESSAGE]);
        $this->putJson(route('records.update', $record->id), ['doctor_share' => 99])->assertStatus(422)->assertJsonValidationErrors(['doctor_share' => Record::PAID_LOCK_MESSAGE]);
        $this->deleteJson(route('records.unmarkDone', $record->id))->assertStatus(422);
        $this->deleteJson(route('records.destroy', $record->id))->assertStatus(422);
        foreach (['doctor' => 'آخر', 'financier_number' => '999', 'done' => false, 'archived' => 1] as $field => $value) {
            try {
                $this->freshRecord($record)->forceFill([$field => $value])->save();
                $this->fail("الحقل {$field} تغيّر على حالة مصروفة");
            } catch (ValidationException $exception) {
                $this->assertArrayHasKey($field, $exception->errors());
            }
        }
        try {
            app(RecordWorkflow::class)->close($this->freshRecord($record), 'death', null, $this->payer);
            $this->fail('أُغلقت حالة مصروفة');
        } catch (ValidationException) {
        }
        $fresh = $this->freshRecord($record);
        $this->assertSame([500, 10, 0], [(int) $fresh->amount, (int) $fresh->doctor_share, (int) $fresh->archived]);
        // غير المقفل يبقى قابلاً للتعديل
        $this->putJson(route('records.update', $record->id), ['notes' => 'ملاحظة'])->assertRedirect();
        $this->assertSame('ملاحظة', $this->freshRecord($record)->notes);

        $logs = Logs::count();
        $this->delete(route('disbursements.destroy', $fresh->disbursement_id))->assertRedirect(route('disbursements.index'));

        $fresh = $this->freshRecord($record);
        $this->assertSame([null, null], [$fresh->disbursement_id, $fresh->paid_amount]);
        $this->assertSame([0, $logs + 1], [Disbursement::count(), Logs::count()]);
        $this->deleteJson(route('records.unmarkDone', $record->id))->assertSuccessful();
    }

    public function test_a_case_is_completed_only_when_paid_and_funded_and_cannot_be_paid_before_funding(): void
    {
        $paid = $this->done(['financier_number' => '5', 'doctor_share' => 10]);
        $unfunded = $this->done(['financier_number' => '6', 'doctor_share' => 10]);
        $five = $this->financier('5', 1);
        $six = $this->financier('6', 0);

        // لا صرف قبل قبض مال الممول
        $this->pay([$unfunded])->assertStatus(422);
        $this->assertNull($this->freshRecord($unfunded)->disbursement_id);
        $this->assertStage(Record::STAGE_DONE, $unfunded);

        $this->pay([$paid])->assertOk();
        $this->assertStage(Record::STAGE_COMPLETED, $paid);

        // سحب القبض يعيدها إلى «تم التنفيذ»
        $five->update(['push_project' => 0]);
        $this->assertStage(Record::STAGE_DONE, $paid);
        $five->update(['push_project' => 1]);
        $this->assertStage(Record::STAGE_COMPLETED, $paid);

        $six->update(['push_project' => 1]);
        $this->pay([$unfunded])->assertOk();
        $this->assertStage(Record::STAGE_COMPLETED, $unfunded);
    }

    public function test_batch_pages_and_sheet_show_the_cases(): void
    {
        $record = $this->done(['name' => 'مريض الكشف', 'doctor' => 'سامي', 'doctor_share' => 10]);
        $id = $this->pay([$record])->assertOk()->json('id');

        $this->actingAs($this->payer)->get(route('disbursements.index'))->assertOk()->assertSee(route('disbursements.show', $id));
        $this->get(route('disbursements.show', $id))->assertOk()->assertSee('مريض الكشف')->assertSee('سامي');
        PDF::shouldReceive('loadView')->once()->withArgs(function ($view, $data) {
            $this->assertStringContainsString('مريض الكشف', view($view, $data)->render());

            return $view === 'dashboard.disbursements.print';
        })->andReturn(new class
        {
            public function stream()
            {
                return response('pdf');
            }
        });
        $this->get(route('disbursements.print', $id))->assertOk();
    }

    public function test_payment_chips_keep_the_default_year_window_and_the_year_can_be_changed(): void
    {
        config(['records.default_from_year' => 2026]);
        Financier::create(['financier_number' => '5', 'name' => 'مقبوض', 'push_project' => 1]);
        $this->done(['financier_number' => '5', 'doctor_share' => 10, 'date' => '2024-03-01']);
        $this->done(['financier_number' => '5', 'doctor_share' => 10, 'date' => '2026-03-01']);
        $this->actingAs($this->payer);
        $get = fn (array $extra) => $this->getJson(route('records.done', $extra + ['draw' => 1, 'start' => 0, 'length' => 100]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('recordsFiltered');

        $this->assertSame(1, $get(['year' => 'recent']));
        $this->assertSame(1, $get(['year' => 'recent', 'payment' => 'ready']));
        $this->assertSame(1, $get(['year' => '2024', 'payment' => 'ready']));
    }

    public function test_select_all_returns_every_payable_case_across_pages(): void
    {
        Financier::create(['financier_number' => '5', 'name' => 'مقبوض', 'push_project' => 1]);
        $a = $this->done(['financier_number' => '5', 'doctor_share' => 10, 'date' => '2026-03-01']);
        $b = $this->done(['financier_number' => '5', 'doctor_share' => 10, 'date' => '2026-03-02']);
        Financier::create(['financier_number' => '6', 'name' => 'لم يقبض', 'push_project' => 0]);
        $this->done(['financier_number' => '6', 'doctor_share' => 10, 'date' => '2026-03-03']); // الممول لم يقبض
        $this->actingAs($this->payer);

        $json = $this->postJson(route('disbursements.selectable'), ['mode' => 'filter', 'stage' => 'done', 'year' => 'recent'])->assertOk()->json();
        // كل غير المصروف يُحدد (ومن لم يقبض ممولُه يُستبعد لاحقاً في المعاينة بسببه)
        $this->assertCount(3, $json['ids']);
        $this->assertContains($a->id, $json['ids']);
        $this->assertContains($b->id, $json['ids']);
        $this->assertSame(3, $json['matched']);

        $this->actingAs($this->makeUser(['records.view']))->postJson(route('disbursements.selectable'), ['mode' => 'filter', 'stage' => 'done'])->assertForbidden();
    }

    public function test_completed_page_and_its_count_include_every_year_by_default(): void
    {
        config(['records.default_from_year' => 2026]);
        $admin = $this->makeSuperAdmin();
        $this->financier('7001', 1);
        $old = $this->done(['financier_number' => '7001', 'doctor_share' => 50, 'date' => '2025-03-01']);
        $batch = Disbursement::create(['paid_on' => now()->toDateString(), 'cases_count' => 1, 'total' => 50]);
        DB::table('records')->where('id', $old->id)->update(['disbursement_id' => $batch->id, 'paid_amount' => 50]);

        $json = $this->actingAs($admin)->get(route('records.completed', ['draw' => 1, 'length' => 100, 'year' => Record::YEAR_RECENT]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json();
        $this->assertContains($old->id, array_column($json['data'], 'edit'));

        $counts = $this->getJson(route('records.stageCounts'))->assertOk()->json('counts');
        $this->assertSame($json['count'], $counts[Record::STAGE_COMPLETED]);
    }

    /** حالة منفذة؛ ممولها (الافتراضي 9000) قابض للمال ما لم يُضبط غير ذلك بـ financier(). */
    private function done(array $attributes = []): Record
    {
        $number = (string) ($attributes['financier_number'] ?? '9000');
        if (! Financier::where('financier_number', $number)->exists()) {
            $this->financier($number, 1);
        }

        return $this->makeRecord($attributes + ['done' => true, 'financier_number' => $number]);
    }

    private function financier(string $number, int $funded): Financier
    {
        return Financier::updateOrCreate(['financier_number' => $number], ['name' => 'ممول '.$number, 'push_project' => $funded]);
    }

    private function ids(array $records): string
    {
        return implode(',', array_map(fn (Record $record) => $record->id, $records));
    }

    private function pay(array $records, array $data = [])
    {
        return $this->actingAs($this->payer)->postJson(route('disbursements.store'), $data + [
            'ids' => $this->ids($records),
            'expected_count' => count($records),
            'expected_total' => array_sum(array_map(fn (Record $record) => (int) $record->doctor_share, $records)),
            'paid_on' => now()->format('Y-m-d'),
        ]);
    }

    private function assertStage(string $stage, Record $record): void
    {
        $this->assertSame($stage, $this->freshRecord($record)->stage);
        $this->assertTrue(Record::query()->stage($stage)->whereKey($record->id)->exists());
    }
}
