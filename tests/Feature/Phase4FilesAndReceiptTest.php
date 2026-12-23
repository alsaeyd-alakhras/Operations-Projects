<?php

namespace Tests\Feature;

use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Services\DisbursementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** الدفعة الرابعة: ملفات الحالة (الخروج إلزامي عند «تمت»)، القبض قبل الصرف، وسند قبض الممول. */
class Phase4FilesAndReceiptTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    /** @var string[] */
    private array $temporary = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(Record::CONSENT_DISK);
    }

    protected function tearDown(): void
    {
        array_map(fn (string $path) => @unlink($path), $this->temporary);
        parent::tearDown();
    }

    private function pdf(string $name = 'ملف.pdf'): UploadedFile
    {
        $this->temporary[] = $path = tempnam(sys_get_temp_dir(), 'p4');
        file_put_contents($path, self::PDF);

        return new UploadedFile($path, $name, null, null, true);
    }

    private function doer(): User
    {
        return $this->makeUser(['records.view', 'records.done']);
    }

    // ===== «تمت» وملف الخروج =====

    public function test_done_needs_no_file_and_files_can_be_added_afterwards(): void
    {
        $user = $this->doer();
        $record = $this->fullRecord(['done' => 0]);

        // لا يُشترط أي ملف لتحديد «تمت»
        $this->ajaxAs($user)->postJson(route('records.markDone', $record->id))->assertOk();
        $fresh = $this->freshRecord($record);
        $this->assertTrue($fresh->isDone());
        $this->assertSame($user->id, (int) $fresh->done_by);
        $this->assertSame(0, $fresh->filesCount());

        // ومن يملك «تمت» وحدها يرفع الملفات بعدها
        $this->ajaxAs($user)->post(route('records.files.store', [$record->id, 'exit']), ['consent' => $this->pdf()])->assertOk();
        $this->assertSame($user->id, (int) $this->freshRecord($record)->consent_uploaded_by);
    }

    public function test_identity_and_other_files_are_optional_and_record_who_uploaded(): void
    {
        $user = $this->makeUser(['records.view', 'records.consent']);
        $record = $this->fullRecord(['done' => 0]);

        foreach (['identity' => 'identity', 'other' => 'other', 'exit' => 'consent'] as $type => $prefix) {
            $this->ajaxAs($user)->post(route('records.files.store', [$record->id, $type]), ['consent' => $this->pdf($type.'.pdf')])
                ->assertOk()->assertJson(['type' => $type]);
            $fresh = $this->freshRecord($record);
            $this->assertMatchesRegularExpression('#\Aconsents/[A-Za-z0-9]{40}\.pdf\z#', $fresh->{$prefix.'_path'});
            $this->assertSame($user->id, (int) $fresh->{$prefix.'_uploaded_by'});
            $this->assertNotNull($fresh->{$prefix.'_uploaded_at'});
        }
        $this->assertSame(3, $this->freshRecord($record)->filesCount());
    }

    public function test_the_files_listing_and_each_file_open_inline_for_viewers_only(): void
    {
        $user = $this->makeUser(['records.view', 'records.consent']);
        $record = $this->fullRecord(['done' => 0]);
        $this->ajaxAs($user)->post(route('records.files.store', [$record->id, 'identity']), ['consent' => $this->pdf('هوية.pdf')])->assertOk();

        $json = $this->ajaxAs($user)->getJson(route('records.files.index', $record->id))->assertOk()->json();
        $byType = collect($json['files'])->keyBy('type');
        $this->assertTrue($byType['identity']['uploaded']);
        $this->assertSame($user->name, $byType['identity']['by']);
        $this->assertFalse($byType['exit']['uploaded']);
        $this->assertStringNotContainsString('consents/', json_encode($json));

        $response = $this->get(route('records.files.show', [$record->id, 'identity']))->assertOk();
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
        $this->assertSame('application/pdf', $response->headers->get('Content-Type'));
        $this->get(route('records.files.show', [$record->id, 'exit']))->assertNotFound();
        $this->get(route('records.files.show', [$record->id, 'bogus']))->assertNotFound();

        $blind = $this->makeUser(['records.view'], ['username' => 'u_p4_blind']);
        $profile = $this->restrictedProfile(['name']);
        $blind->forceFill(['column_profile_id' => $profile->id])->save();
        $this->actingAs($blind->fresh())->getJson(route('records.files.index', $record->id))->assertForbidden();
    }

    // ===== القبض قبل الصرف =====

    public function test_payout_needs_the_financier_to_have_received_the_money(): void
    {
        Financier::create(['financier_number' => '987101', 'name' => 'مقبوض', 'push_project' => 1]);
        Financier::create(['financier_number' => '987102', 'name' => 'غير مقبوض', 'push_project' => 0]);
        $received = $this->makeRecord(['done' => 1, 'financier_number' => '987101', 'doctor_share' => 100]);
        $pending = $this->makeRecord(['done' => 1, 'financier_number' => '987102', 'doctor_share' => 80]);

        $this->assertNull(DisbursementService::blockReason($received));
        $this->assertSame(DisbursementService::REASON_NOT_FUNDED, DisbursementService::blockReason($pending));

        $user = $this->makeUser(['records.view', 'records.disburse', 'records.financial']);
        $json = $this->actingAs($user)->postJson(route('disbursements.preview'), ['mode' => 'ids', 'ids' => $received->id.','.$pending->id])->assertOk()->json();
        $this->assertSame([1, 100], [$json['count'], $json['total']]);
        $this->assertSame(DisbursementService::REASON_NOT_FUNDED, $json['excluded'][0]['reason']);

        $this->actingAs($user)->postJson(route('disbursements.store'), [
            'ids' => (string) $pending->id, 'expected_count' => 1, 'expected_total' => 80, 'paid_on' => now()->format('Y-m-d'),
        ])->assertStatus(422);
        $this->assertNull($this->freshRecord($pending)->disbursement_id);
    }

    public function test_the_done_page_tabs_split_by_receipt(): void
    {
        Financier::create(['financier_number' => '987111', 'name' => 'مقبوض', 'push_project' => 1]);
        Financier::create(['financier_number' => '987112', 'name' => 'غير مقبوض']);
        $received = $this->makeRecord(['done' => 1, 'financier_number' => '987111', 'name' => 'قبض كامل', 'date' => now()->format('Y-m-d')]);
        $pending = $this->makeRecord(['done' => 1, 'financier_number' => '987112', 'name' => 'انتظار قبض', 'date' => now()->format('Y-m-d')]);

        $ids = fn (string $payment) => Record::query()->whereIn('id', [$received->id, $pending->id])->payment($payment)->pluck('id')->all();
        $this->assertSame([$pending->id], $ids('unfunded'));
        $this->assertSame([$received->id], $ids('ready'));
    }

    // ===== سند قبض الممول =====

    private function financierForm(array $extra = []): array
    {
        return $extra + ['name' => 'ممول سند', 'stage' => 'أولى', 'amount_ils' => 5, 'number_cases' => 2];
    }

    public function test_ticking_received_requires_a_receipt_file(): void
    {
        $user = $this->makeUser(['financiers.view', 'financiers.create', 'financiers.update']);

        $this->actingAs($user)->post(route('financiers.store'), $this->financierForm(['financier_number' => 987201, 'push_project' => 'on']))
            ->assertSessionHasErrors(['receipt' => Financier::REASON_NEEDS_RECEIPT]);
        $this->assertDatabaseMissing('financiers', ['financier_number' => '987201']);

        $this->actingAs($user)->post(route('financiers.store'), $this->financierForm(['financier_number' => 987201, 'push_project' => 'on', 'receipt' => $this->pdf('سند.pdf')]))
            ->assertSessionHasNoErrors();
        $financier = Financier::where('financier_number', '987201')->sole();
        $this->assertSame(1, (int) $financier->push_project);
        $this->assertSame($user->id, (int) $financier->receipt_uploaded_by);
        $this->assertNotNull($financier->receipt_uploaded_at);
        Storage::disk(Record::CONSENT_DISK)->assertExists($financier->receipt_path);

        $response = $this->actingAs($user)->get(route('financiers.receipt', $financier->id))->assertOk();
        // صفحة التعديل تعرض من رفع السند ومتى
        $this->actingAs($user)->get(route('financiers.edit', $financier->id))->assertOk()->assertSee($user->name);
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
    }

    public function test_receipt_is_asked_only_on_the_first_tick_and_a_stored_one_is_enough(): void
    {
        $user = $this->makeUser(['financiers.view', 'financiers.update']);
        // مقبوض سابقاً بلا سند: تعديل غيره لا يطلب السند
        $legacy = Financier::create(['financier_number' => '987211', 'name' => 'قديم', 'stage' => 'أولى', 'amount_ils' => 5, 'push_project' => 1]);
        $this->actingAs($user)->put(route('financiers.update', $legacy->id), $this->financierForm(['financier_number' => 987211, 'push_project' => 'on', 'name' => 'قديم معدل']))
            ->assertSessionHasNoErrors();

        // غير مقبوض يُقبض الآن: السند مطلوب
        $fresh = Financier::create(['financier_number' => '987212', 'name' => 'جديد', 'stage' => 'أولى', 'amount_ils' => 5]);
        $this->actingAs($user)->put(route('financiers.update', $fresh->id), $this->financierForm(['financier_number' => 987212, 'push_project' => 'on']))
            ->assertSessionHasErrors('receipt');
        $this->assertSame(0, (int) $fresh->fresh()->push_project);

        // سند مرفوع سابقاً يكفي
        $fresh->forceFill(['receipt_path' => 'financier-receipts/x.pdf', 'receipt_name' => 'x.pdf'])->save();
        $this->actingAs($user)->put(route('financiers.update', $fresh->id), $this->financierForm(['financier_number' => 987212, 'push_project' => 'on']))
            ->assertSessionHasNoErrors();
        $this->assertSame(1, (int) $fresh->fresh()->push_project);
    }

    public function test_files_and_receipts_are_closed_to_users_without_the_right_ability(): void
    {
        $record = $this->fullRecord(['done' => 0]);
        $uploader = $this->makeUser(['records.view', 'records.consent']);
        $this->ajaxAs($uploader)->post(route('records.files.store', [$record->id, 'identity']), ['consent' => $this->pdf()])->assertOk();

        // لا يرى السجلات: لا قائمة ولا فتح ولا رفع
        $nobody = $this->makeUser([]);
        $this->actingAs($nobody)->getJson(route('records.files.index', $record->id))->assertForbidden();
        $this->actingAs($nobody)->get(route('records.files.show', [$record->id, 'identity']))->assertForbidden();
        $this->ajaxAs($nobody)->post(route('records.files.store', [$record->id, 'other']), ['consent' => $this->pdf()])->assertForbidden();

        // يرى السجلات فقط: يشاهد ولا يرفع
        $viewer = $this->makeUser(['records.view']);
        $this->actingAs($viewer)->get(route('records.files.show', [$record->id, 'identity']))->assertOk();
        $this->ajaxAs($viewer)->post(route('records.files.store', [$record->id, 'other']), ['consent' => $this->pdf()])->assertForbidden();

        // سند القبض يحتاج عرض الممولين
        $financier = Financier::create(['financier_number' => '987301', 'name' => 'ممول', 'receipt_path' => 'financier-receipts/x.pdf', 'receipt_name' => 'x.pdf']);
        $this->actingAs($nobody)->get(route('financiers.receipt', $financier->id))->assertForbidden();
    }

    public function test_every_step_can_be_taken_back_in_the_right_order(): void
    {
        Financier::create(['financier_number' => '987401', 'name' => 'مقبوض', 'push_project' => 1]);
        $user = $this->makeUser(['records.view', 'records.done', 'records.disburse', 'records.financial']);
        $record = $this->makeRecord(['done' => 0, 'financier_number' => '987401', 'doctor_share' => 120, 'consent_path' => 'consents/x.pdf', 'consent_name' => 'x.pdf']);
        $done = fn () => $this->ajaxAs($user)->postJson(route('records.markDone', $record->id));
        $undo = fn () => $this->ajaxAs($user)->deleteJson(route('records.unmarkDone', $record->id));

        // «تمت» بالخطأ تُلغى، وتُعاد دون إعادة رفع الملف
        $done()->assertOk();
        $undo()->assertOk();
        $this->assertFalse($this->freshRecord($record)->isDone());
        $this->assertTrue($this->freshRecord($record)->hasFile('exit'));
        $done()->assertOk();

        // بعد الصرف: لا تُلغى «تمت» إلا بعد إلغاء الدفعة، والحالة تصير مكتملة
        $this->actingAs($user);
        $batch = app(DisbursementService::class)->pay([$record->id], 1, 120, null, now()->format('Y-m-d'), null, $user);
        $this->assertSame(Record::STAGE_COMPLETED, $this->freshRecord($record)->stage);
        $undo()->assertStatus(422);
        $this->assertTrue($this->freshRecord($record)->isDone());

        // إلغاء الدفعة تعيدها إلى «تم التنفيذ» وتفتح القفل
        $this->actingAs($user)->delete(route('disbursements.destroy', $batch->id))->assertRedirect();
        $this->assertSame(Record::STAGE_DONE, $this->freshRecord($record)->stage);
        $undo()->assertOk();
        $this->assertFalse($this->freshRecord($record)->isDone());
    }

    public function test_payout_notices_are_optional_files_on_the_financier(): void
    {
        $editor = $this->makeUser(['financiers.view', 'financiers.update']);
        $viewer = $this->makeUser(['financiers.view']);
        $nobody = $this->makeUser([]);
        $financier = Financier::create(['financier_number' => '987501', 'name' => 'ممول إشعارات', 'stage' => 'أولى', 'amount_ils' => 5]);

        // أكثر من إشعار، كل واحد يسجل من رفعه
        foreach (['إشعار 1.pdf', 'كشف تحويل.pdf'] as $name) {
            $this->actingAs($editor)->post(route('financiers.notices.store', $financier->id), ['notice' => $this->pdf($name)])->assertSessionHasNoErrors();
        }
        $notices = $financier->notices()->orderBy('id')->get();
        $this->assertCount(2, $notices);
        $this->assertSame($editor->id, (int) $notices[0]->uploaded_by);
        $this->assertMatchesRegularExpression('#\Afinancier-notices/[A-Za-z0-9]{40}\.pdf\z#', $notices[0]->path);

        // من يعرض الممولين يفتحه داخل المتصفح ولا يرفع ولا يحذف
        $response = $this->actingAs($viewer)->get(route('financiers.notices.show', [$financier->id, $notices[0]->id]))->assertOk();
        $this->assertStringContainsString('inline', $response->headers->get('Content-Disposition'));
        $this->actingAs($viewer)->post(route('financiers.notices.store', $financier->id), ['notice' => $this->pdf()])->assertForbidden();
        $this->actingAs($viewer)->delete(route('financiers.notices.destroy', [$financier->id, $notices[0]->id]))->assertForbidden();
        $this->actingAs($nobody)->get(route('financiers.notices.show', [$financier->id, $notices[0]->id]))->assertForbidden();

        // إشعار ممول آخر لا يُفتح عبر هذا الممول
        $other = Financier::create(['financier_number' => '987502', 'name' => 'آخر', 'stage' => 'أولى', 'amount_ils' => 5]);
        $this->actingAs($viewer)->get(route('financiers.notices.show', [$other->id, $notices[0]->id]))->assertNotFound();

        // الحذف يزيل الملف والسجل
        $this->actingAs($editor)->delete(route('financiers.notices.destroy', [$financier->id, $notices[1]->id]))->assertRedirect();
        $this->assertSame(1, $financier->notices()->count());
        Storage::disk(Record::CONSENT_DISK)->assertMissing($notices[1]->path);

        // حذف الممول يحذف إشعاراته
        $path = $notices[0]->path;
        $financier->delete();
        Storage::disk(Record::CONSENT_DISK)->assertMissing($path);
        $this->assertSame(0, \App\Models\FinancierNotice::where('financier_id', $financier->id)->count());
    }

    public function test_the_done_table_shows_and_filters_by_the_allocation_number(): void
    {
        Financier::create(['financier_number' => '987601', 'name' => 'جمعية أ', 'type' => 'association', 'allocation_year' => 2026, 'allocation_number' => 1268]);
        Financier::create(['financier_number' => '987602', 'name' => 'جمعية ب', 'type' => 'association', 'allocation_year' => 2025, 'allocation_number' => 1268]);
        Financier::create(['financier_number' => '987603', 'name' => 'خارجي', 'amount_ils' => 5]);
        foreach (['987601', '987602', '987603'] as $number) {
            $this->makeRecord(['done' => 1, 'financier_number' => $number]);
        }
        $user = $this->makeUser(['records.view']);
        $get = fn (array $extra = []) => $this->actingAs($user)->getJson(route('records.done', $extra + ['draw' => 1, 'start' => 0, 'length' => 100]), ['X-Requested-With' => 'XMLHttpRequest'])->assertOk()->json('data');

        $all = collect($get())->pluck('allocation', 'financier_number');
        $this->assertSame('1268 · 2026', $all['987601']);
        $this->assertSame('1268 · 2025', $all['987602']);
        $this->assertNull($all['987603']);

        $filtered = collect($get(['filters' => json_encode(['allocation' => ['values' => ['1268']]])]))->pluck('financier_number')->sort()->values()->all();
        $this->assertSame(['987601', '987602'], $filtered);
    }

    public function test_attachment_and_receipt_can_be_saved_together(): void
    {
        $editor = $this->makeUser(['financiers.view', 'financiers.update']);
        $financier = Financier::create(['financier_number' => '987504', 'name' => 'ممول الاثنين', 'stage' => null, 'amount_ils' => 5]);

        $this->actingAs($editor)->put(route('financiers.update', $financier->id), [
            'financier_number' => '987504', 'name' => 'ممول الاثنين', 'amount_ils' => 5, 'push_project' => 'on',
            'attachment' => $this->pdf('تخصيص.pdf'), 'receipt' => $this->pdf('سند.pdf'),
        ])->assertSessionHasNoErrors();

        $financier->refresh();
        $this->assertNotNull($financier->attachment_path);
        $this->assertTrue($financier->hasReceipt());
        $this->assertSame(1, (int) $financier->push_project);
    }

    public function test_several_notices_upload_together_and_one_bad_file_saves_none(): void
    {
        $editor = $this->makeUser(['financiers.view', 'financiers.update']);
        $financier = Financier::create(['financier_number' => '987503', 'name' => 'ممول عدة إشعارات', 'stage' => 'أولى', 'amount_ils' => 5]);

        $this->actingAs($editor)->post(route('financiers.notices.store', $financier->id), [
            'notices' => [$this->pdf('أ.pdf'), $this->pdf('ب.pdf'), $this->pdf('ج.pdf')],
        ])->assertSessionHasNoErrors();
        $this->assertSame(3, $financier->notices()->count());

        // ملف zip حقيقي يُقبل، وملف باسم zip ومحتواه غير ذلك يُرفض كله
        $path = tempnam(sys_get_temp_dir(), 'zp');
        $archive = new \ZipArchive;
        $archive->open($path, \ZipArchive::OVERWRITE);
        $archive->addFromString('a.txt', 'x');
        $archive->close();
        $real = new \Illuminate\Http\UploadedFile($path, 'ملفات.zip', 'application/zip', null, true);
        $this->actingAs($editor)->post(route('financiers.notices.store', $financier->id), ['notices' => [$real]])->assertSessionHasNoErrors();
        $this->assertSame(4, $financier->notices()->count());

        $fake = \Illuminate\Http\UploadedFile::fake()->createWithContent('مزيف.zip', 'not a zip');
        $this->actingAs($editor)->post(route('financiers.notices.store', $financier->id), [
            'notices' => [$this->pdf('د.pdf'), $fake],
        ])->assertSessionHasErrors('notices');
        $this->assertSame(4, $financier->notices()->count());
    }

    public function test_batch_pages_list_filter_edit_and_update_a_batch(): void
    {
        Financier::create(['financier_number' => '987601', 'name' => 'مقبوض', 'push_project' => 1]);
        $user = $this->makeUser(['records.view', 'records.disburse', 'records.financial']);
        $record = $this->makeRecord(['done' => 1, 'financier_number' => '987601', 'doctor' => 'سامي', 'doctor_share' => 300]);
        $this->actingAs($user);
        $batch = app(DisbursementService::class)->pay([$record->id], 1, 300, null, now()->format('Y-m-d'), 'دفعة أولى', $user);

        $this->get(route('disbursements.index'))->assertOk()->assertSee('عرض')->assertSee('تعديل')->assertSee('طباعة')->assertSee('إلغاء')->assertSee('دفعة أولى');
        $this->get(route('disbursements.index', ['q' => 'غير موجود تماماً']))->assertOk()->assertDontSee('دفعة أولى')->assertSee('مطابقة للبحث');
        $this->get(route('disbursements.index', ['from' => now()->addDay()->format('Y-m-d')]))->assertOk()->assertDontSee('دفعة أولى');
        $this->get(route('disbursements.show', $batch->id))->assertOk()->assertSee('ملخص حسب الطبيب')->assertSee('سامي');
        $this->get(route('disbursements.edit', $batch->id))->assertOk()->assertSee('حفظ التعديلات');

        $yesterday = now()->subDay()->format('Y-m-d');
        $this->put(route('disbursements.update', $batch->id), ['paid_on' => $yesterday, 'notes' => ' معدلة '])->assertRedirect(route('disbursements.show', $batch->id));
        $fresh = $batch->fresh();
        $this->assertSame([$yesterday, 'معدلة', 1, 300], [$fresh->paid_on->format('Y-m-d'), $fresh->notes, $fresh->cases_count, $fresh->total]);
        $this->put(route('disbursements.update', $batch->id), ['paid_on' => now()->addDays(3)->format('Y-m-d')])->assertSessionHasErrors('paid_on');

        // بلا صلاحية الصرف: لا تعديل ولا عرض
        $viewer = $this->makeUser(['records.view']);
        $this->actingAs($viewer)->get(route('disbursements.edit', $batch->id))->assertForbidden();
        $this->actingAs($viewer)->put(route('disbursements.update', $batch->id), ['paid_on' => $yesterday])->assertForbidden();
    }
}
