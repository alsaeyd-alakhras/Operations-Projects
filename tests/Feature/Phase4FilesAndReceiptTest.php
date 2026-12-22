<?php

namespace Tests\Feature;

use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Services\DisbursementService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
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

    public function test_done_is_refused_without_an_exit_file_and_accepted_with_one(): void
    {
        $user = $this->doer();
        $record = $this->fullRecord(['done' => 0]);

        $this->ajaxAs($user)->postJson(route('records.markDone', $record->id))
            ->assertStatus(422)->assertJsonValidationErrors('done');
        $this->assertFalse($this->freshRecord($record)->isDone());

        // من يملك «تمت» وحدها يرفع ملف الخروج
        $this->ajaxAs($user)->post(route('records.files.store', [$record->id, 'exit']), ['consent' => $this->pdf()])->assertOk();
        $this->ajaxAs($user)->postJson(route('records.markDone', $record->id))->assertOk();

        $fresh = $this->freshRecord($record);
        $this->assertTrue($fresh->isDone());
        $this->assertSame($user->id, (int) $fresh->done_by);
        $this->assertSame($user->id, (int) $fresh->consent_uploaded_by);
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
        $this->assertTrue($byType['exit']['required']);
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
}
