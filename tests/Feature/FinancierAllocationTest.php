<?php

namespace Tests\Feature;

use App\Models\Financier;
use App\Models\User;
use App\Services\AllocationClient;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** الدفعة الثانية: نوع الممول، ربطه بتخصيص من برنامج التخصيصات، ومرفقه. لا اتصال حقيقي بالشبكة. */
class FinancierAllocationTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeSuperAdmin();
        DB::table('financiers')->delete();
        DB::table('records')->delete();
        config(['services.allocations.url' => 'http://allocations.test/api', 'services.allocations.token' => 'secret']);
        Storage::fake('local');
        Http::preventStrayRequests();
    }

    public function test_the_picker_lists_allocations_and_marks_linked_and_ambiguous_ones(): void
    {
        $this->fakeApi([$this->item(988), $this->item(5, 'مؤسسة أ'), $this->item(5, 'مؤسسة ب'), $this->item(7), ['year' => 'x']]);
        Financier::create(['financier_number' => '1001', 'name' => 'مربوط', 'type' => 'association', 'allocation_year' => 2026, 'allocation_number' => 7]);

        $list = $this->actingAs($this->admin)->getJson(route('financiers.allocations'))->assertOk()->json('allocations');

        $this->assertSame([null, 'مربوط', null, null], array_column($list, 'linked_to'));
        $this->assertSame([false, false, true, true], array_column($list, 'ambiguous'));
        $this->assertStringNotContainsString('secret', json_encode($list));
        Http::assertSent(fn ($request) => $request->hasHeader('Authorization', 'Bearer secret'));

        $this->actingAs($this->makeUser(['financiers.view']))->getJson(route('financiers.allocations'))->assertForbidden();
    }

    public function test_an_association_financier_has_its_own_number_and_takes_the_allocation_number_from_the_api(): void
    {
        $this->fakeApi([$this->item(988, 'مؤسسة الصحة', 5320.75)]);

        $this->actingAs($this->admin)->post(route('financiers.store'), $this->form([
            'type' => 'association', 'allocation' => '2026-988',
            'financier_number' => '5', 'name' => 'اسم معدل', 'amount_ils' => 1,
        ]))->assertSessionHasNoErrors()->assertSessionHas('success', 'تم اضافة ممول جديد بنجاح، رقمه 5');

        $this->assertDatabaseHas('financiers', [
            'financier_number' => '5', 'name' => 'اسم معدل', 'amount_ils' => 1,
            'type' => 'association', 'allocation_year' => 2026, 'allocation_number' => 988, 'stage' => 'أولى',
        ]);
    }

    public function test_an_unknown_ambiguous_or_already_linked_allocation_is_refused(): void
    {
        $this->fakeApi([$this->item(1), $this->item(5, 'مؤسسة أ'), $this->item(5, 'مؤسسة ب')]);
        Financier::create(['financier_number' => '1001', 'name' => 'مربوط', 'type' => 'association', 'allocation_year' => 2026, 'allocation_number' => 1]);

        foreach (['', 'abc', '2026-2', '2026-5', '2026-1'] as $allocation) {
            $this->actingAs($this->admin)->post(route('financiers.store'), $this->form(['type' => 'association', 'allocation' => $allocation]))
                ->assertSessionHasErrors('allocation');
        }
        $this->assertSame(1, Financier::count());
    }

    public function test_an_external_financier_is_added_while_the_api_is_down_or_not_configured(): void
    {
        Http::fake(['*' => Http::response('error', 500)]);

        $this->actingAs($this->admin)->get(route('financiers.create'))->assertOk()->assertSee('value="1001"', false);
        $this->post(route('financiers.store'), $this->form(['type' => 'external', 'financier_number' => 1001]))->assertSessionHasNoErrors();
        $this->getJson(route('financiers.allocations'))->assertStatus(503)->assertJson(['message' => AllocationClient::REASON_UNAVAILABLE]);
        $this->post(route('financiers.store'), $this->form(['type' => 'association', 'allocation' => '2026-1']))
            ->assertSessionHasErrors(['allocation' => AllocationClient::REASON_UNAVAILABLE]);

        config(['services.allocations.url' => null]);
        $this->getJson(route('financiers.allocations'))->assertStatus(503)->assertJson(['message' => AllocationClient::REASON_NOT_CONFIGURED]);

        $this->assertDatabaseHas('financiers', ['financier_number' => '1001', 'type' => 'external', 'allocation_year' => null]);
        $this->assertSame(1002, Financier::suggestedNumber());
    }

    public function test_external_numbers_are_unique_and_below_the_association_range(): void
    {
        Financier::create(['financier_number' => '1001', 'name' => 'موجود']);

        foreach (['1001', (string) Financier::ASSOCIATION_FLOOR, '20260988', '0'] as $number) {
            $this->actingAs($this->admin)->post(route('financiers.store'), $this->form(['financier_number' => $number]))
                ->assertSessionHasErrors('financier_number');
        }
        // أرقام الجمعية لا ترفع تسلسل الخارجي
        Financier::create(['financier_number' => '20260988', 'name' => 'جمعية', 'type' => 'association']);
        $this->assertSame(1002, Financier::suggestedNumber());
    }

    public function test_linking_an_existing_external_financier_keeps_its_number_and_records_and_adds_the_allocation(): void
    {
        $this->fakeApi([$this->item(988, 'اسم التخصيص', 900)]);
        $financier = Financier::create(['financier_number' => '9', 'name' => 'قديم', 'stage' => 'أولى', 'amount_ils' => 10, 'number_cases' => 1]);
        $this->makeRecord(['financier_number' => '9']);
        $before = DB::table('records')->get()->toJson();

        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form([
            'type' => 'association', 'allocation' => '2026-988', 'financier_number' => '9', 'name' => 'اسم التخصيص', 'amount_ils' => 900,
        ]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '9', 'type' => 'association', 'name' => 'اسم التخصيص', 'allocation_year' => 2026, 'allocation_number' => 988]);
        $this->assertSame($before, DB::table('records')->get()->toJson());
        $this->assertSame('988 · 2026', $financier->fresh()->allocationLabel());
    }

    public function test_the_financier_number_and_the_allocation_number_are_separate_with_their_own_numbering(): void
    {
        $this->assertSame(1001, Financier::suggestedNumber());
        $this->assertSame(Financier::ASSOCIATION_FIRST, Financier::suggestedAssociationNumber());

        $this->fakeApi([$this->item(1268, 'جمعية الوفاء', 5800)]);
        $this->actingAs($this->admin)->post(route('financiers.store'), $this->form([
            'type' => 'association', 'allocation' => '2026-1268', 'financier_number' => (string) Financier::suggestedAssociationNumber(),
        ]))->assertSessionHasNoErrors();

        // رقم الجمعية التالي يتبع تسلسلها، والخارجي لا يتأثر
        $this->assertSame(Financier::ASSOCIATION_FIRST + 1, Financier::suggestedAssociationNumber());
        $this->assertSame(1001, Financier::suggestedNumber());
        $this->assertSame('1268 · 2026', Financier::where('financier_number', (string) Financier::ASSOCIATION_FIRST)->sole()->allocationLabel());

        // رقم الممول لا يتكرر حتى لو من نوع آخر
        $this->post(route('financiers.store'), $this->form(['financier_number' => (string) Financier::ASSOCIATION_FIRST]))->assertSessionHasErrors('financier_number');
        $this->getJson(route('financiers.checkNumber', ['number' => '1', 'type' => 'association']))->assertJson(['suggested' => Financier::ASSOCIATION_FIRST + 1]);
    }

    public function test_a_linked_financier_keeps_its_number_while_name_and_amount_are_editable(): void
    {
        $financier = Financier::create(['financier_number' => '20260988', 'name' => 'من التخصيص', 'stage' => 'أولى', 'amount_ils' => 900, 'number_cases' => 1, 'type' => 'association', 'allocation_year' => 2026, 'allocation_number' => 988]);

        // حفظ بدون اختيار (وبدون اتصال بالبرنامج): النوع والرقم ثابتان، والاسم والمبلغ من النموذج
        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form([
            'financier_number' => '20260988', 'name' => 'اسم المستخدم', 'amount_ils' => 750, 'stage' => 'ثانية',
        ]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '20260988', 'type' => 'association', 'name' => 'اسم المستخدم', 'amount_ils' => 750, 'stage' => 'ثانية', 'allocation_number' => 988]);
        Http::assertNothingSent();

        $this->put(route('financiers.update', $financier->id), $this->form(['name' => '', 'amount_ils' => '']))
            ->assertSessionHasErrors(['name', 'amount_ils']);

        // لا يُبدل بتخصيص آخر، وإعادة اختيار التخصيص نفسه تحدّث الاسم والمبلغ
        $this->fakeApi([$this->item(1200, 'آخر', 5), $this->item(988, 'المحدث', 800)]);
        $this->put(route('financiers.update', $financier->id), $this->form(['type' => 'association', 'financier_number' => '20260988', 'allocation' => '2026-1200', 'name' => 'آخر', 'amount_ils' => 5]))
            ->assertSessionHasErrors('allocation');
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'allocation_number' => 988, 'name' => 'اسم المستخدم']);
        $this->put(route('financiers.update', $financier->id), $this->form(['type' => 'association', 'financier_number' => '20260988', 'allocation' => '2026-988', 'name' => 'المحدث', 'amount_ils' => 800]))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '20260988', 'allocation_number' => 988, 'name' => 'المحدث']);

        $this->get(route('financiers.edit', $financier->id))->assertOk()->assertSee('التخصيص الحالي')
            ->assertSee('value="20260988"', false)->assertSee('placeholder="من التخصيص المختار" value="988"', false)->assertSee('سنة التخصيص 2026');

        // اختيار «خارجي» صراحة يفصله عن التخصيص
        $this->put(route('financiers.update', $financier->id), $this->form(['type' => 'external', 'financier_number' => '20260988']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'type' => 'external', 'allocation_year' => null, 'allocation_number' => null]);
    }

    public function test_an_old_allocations_program_is_filtered_and_capped_here(): void
    {
        // يتجاهل q و limit و budget_number ولا يرسل meta
        $items = [$this->item(5, 'مؤسسة الإغاثة'), $this->item(5, 'مؤسسة أخرى')];
        foreach (range(1000, 1149) as $number) {
            $items[] = ['date' => '2026-05-01'] + $this->item($number);
        }
        $this->fakeApi($items);

        $json = $this->actingAs($this->admin)->getJson(route('financiers.allocations'))->assertOk()->json();
        $this->assertCount(AllocationClient::LIMIT, $json['allocations']);
        $this->assertTrue($json['truncated']);
        $this->assertSame(['2026-1149', '2026-1050'], [$json['allocations'][0]['key'], $json['allocations'][99]['key']]);

        // البحث بتوحيد الحروف؛ والشريك المستبعد بالبحث لا يلغي علامة التكرار
        $json = $this->getJson(route('financiers.allocations', ['q' => 'الاغاثه']))->assertOk()->json();
        $this->assertSame([['2026-5', true]], array_map(fn ($item) => [$item['key'], $item['ambiguous']], $json['allocations']));
        $this->assertFalse($json['truncated']);
        $this->assertSame(['2026-1100'], array_column($this->getJson(route('financiers.allocations', ['q' => '١١٠٠']))->json('allocations'), 'key'));

        // الحفظ يبحث عن التخصيص نفسه ولو كان خارج أحدث 100
        $this->post(route('financiers.store'), $this->form(['type' => 'association', 'allocation' => '2026-1000']))->assertSessionHasNoErrors();
        $this->post(route('financiers.store'), $this->form(['type' => 'association', 'allocation' => '2026-5']))->assertSessionHasErrors('allocation');
        $this->assertDatabaseHas('financiers', ['allocation_year' => 2026, 'allocation_number' => 1000]);
    }

    public function test_the_search_and_exact_lookup_are_sent_to_the_allocations_program(): void
    {
        Http::fake(['allocations.test/*' => Http::response([
            'data' => [$this->item(7) + ['ambiguous' => true]],
            'meta' => ['total' => 300, 'truncated' => true],
        ])]);

        $json = $this->actingAs($this->admin)->getJson(route('financiers.allocations', ['q' => 'صحة']))->assertOk()->json();
        $this->assertSame([true, true], [$json['truncated'], $json['allocations'][0]['ambiguous']]);
        Http::assertSent(fn ($request) => $request['q'] === 'صحة' && (int) $request['limit'] === 100);

        // علامة التكرار من البرنامج تمنع الربط ولو وصل عنصر واحد
        $this->post(route('financiers.store'), $this->form(['type' => 'association', 'allocation' => '2026-7']))->assertSessionHasErrors('allocation');
        Http::assertSent(fn ($request) => (int) ($request['year'] ?? 0) === 2026 && (int) ($request['budget_number'] ?? 0) === 7);

        $this->assertSame(['2026-7'], array_column($this->getJson(route('financiers.allocations', ['key' => '2026-7']))->json('allocations'), 'key'));
        $this->getJson(route('financiers.allocations', ['key' => 'x']))->assertStatus(422);
        $this->assertSame(0, Financier::count());
    }

    public function test_the_attachment_is_private_replaced_and_deleted_with_the_financier(): void
    {
        $pdf = fn (string $name) => UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF");

        $this->actingAs($this->admin)->post(route('financiers.store'), $this->form(['financier_number' => 1001, 'attachment' => $pdf('تخصيص.pdf')]))
            ->assertSessionHasNoErrors();
        $financier = Financier::where('financier_number', '1001')->sole();
        $first = $financier->attachment_path;
        Storage::disk('local')->assertExists($first);
        $this->assertStringStartsWith(Financier::ATTACHMENT_DIRECTORY.'/', $first);
        $this->assertSame('تخصيص.pdf', $financier->attachment_name);

        $row = $this->getJson(route('financiers.index'), ['X-Requested-With' => 'XMLHttpRequest'])->json('data.0');
        $this->assertSame(route('financiers.attachment', $financier->id), $row['attachment_url']);
        $this->assertArrayNotHasKey('attachment_path', $row);

        $this->get(route('financiers.attachment', $financier->id))->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->actingAs($this->makeUser(['records.view']))->get(route('financiers.attachment', $financier->id))->assertForbidden();

        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '1001', 'attachment' => $pdf('جديد.pdf')]))
            ->assertSessionHasNoErrors();
        Storage::disk('local')->assertMissing($first);
        $second = $financier->fresh()->attachment_path;

        // تعديل بدون ملف يبقي المرفق، والملف المخالف لا يغير شيئاً
        $this->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '1001']))->assertSessionHasNoErrors();
        $this->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '1001', 'name' => 'لا', 'attachment' => UploadedFile::fake()->createWithContent('x.pdf', '<script></script>')]))
            ->assertSessionHasErrors('attachment');
        $this->assertSame([$second, 'ممول'], [$financier->fresh()->attachment_path, $financier->fresh()->name]);

        $this->delete(route('financiers.destroy', $financier->id));
        Storage::disk('local')->assertMissing($second);
    }

    public function test_the_type_is_listed_filtered_and_exported(): void
    {
        Financier::create(['financier_number' => '1001', 'name' => 'خارجي']);
        Financier::create(['financier_number' => '20260001', 'name' => 'جمعية', 'type' => 'association']);

        $json = $this->actingAs($this->admin)->getJson(route('financiers.index', ['filters' => json_encode(['type' => ['values' => ['association']]])]), ['X-Requested-With' => 'XMLHttpRequest'])
            ->assertOk()->json();

        $this->assertSame(['20260001'], array_column($json['data'], 'financier_number'));
        $this->assertSame('association', $json['data'][0]['type']);
        $this->get(route('financiers.index'))->assertOk()->assertSee('من الجمعية');
    }

    private function fakeApi(array $data): void
    {
        Http::fake(['allocations.test/*' => Http::response(['data' => $data])]);
    }

    private function item(int $number, string $name = 'مؤسسة', float $amount = 100): array
    {
        return ['year' => 2026, 'budget_number' => $number, 'date' => '2026-03-01', 'organization_name' => $name, 'amount_ils' => $amount, 'rate_estimated' => false];
    }

    private function form(array $attributes = []): array
    {
        static $next = 7000;

        return $attributes + ['financier_number' => (string) $next++, 'name' => 'ممول', 'stage' => 'أولى', 'amount_ils' => 5, 'number_cases' => 2];
    }
}
