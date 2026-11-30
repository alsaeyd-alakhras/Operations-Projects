<?php

namespace Tests\Feature;

use App\Models\Doctor;
use App\Models\Logs;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DoctorPageTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        Doctor::query()->delete();
    }

    public function test_guests_are_redirected_to_login(): void
    {
        $this->get(route('doctors.index'))->assertRedirect(route('login'));
        $this->post(route('doctors.store'), ['name' => 'طبيب'])->assertRedirect(route('login'));
        $this->assertSame(0, Doctor::count());
    }

    public function test_every_action_needs_its_own_permission(): void
    {
        $doctor = $this->doctor('محمد العديني');
        $other = $this->doctor('محمد السرحي');

        // معه كل صلاحيات الأطباء عدا المطلوبة
        $all = ['doctors.view', 'doctors.create', 'doctors.update', 'doctors.delete'];
        $routes = [
            'doctors.view' => [['get', route('doctors.index'), []]],
            'doctors.create' => [['get', route('doctors.create'), []], ['post', route('doctors.store'), ['name' => 'طبيب جديد']]],
            'doctors.update' => [
                ['get', route('doctors.edit', $doctor), []],
                ['put', route('doctors.update', $doctor), ['name' => 'اسم آخر']],
                ['post', route('doctors.merge'), ['source_id' => $doctor->id, 'target_id' => $other->id]],
            ],
            'doctors.delete' => [['delete', route('doctors.destroy', $doctor), []]],
        ];

        foreach ($routes as $ability => $requests) {
            $this->actingAs($this->makeUser(array_values(array_diff($all, [$ability]))));
            foreach ($requests as [$method, $url, $data]) {
                $this->{$method}($url, $data)->assertForbidden();
            }
        }

        $this->assertEqualsCanonicalizing(['محمد العديني', 'محمد السرحي'], Doctor::pluck('name')->all());
    }

    public function test_buttons_follow_permissions(): void
    {
        $doctor = $this->doctor('محمد العديني');
        $this->doctor('محمد السرحي');

        $this->actingAs($this->makeUser(['doctors.view']))->get(route('doctors.index'))->assertOk()
            ->assertSee('محمد العديني')
            ->assertDontSee('href="'.route('doctors.create').'"', false)
            ->assertDontSee('href="'.route('doctors.edit', $doctor).'"', false)
            ->assertDontSee('doc-delete-form', false)
            ->assertDontSee('mergeDoctor', false);

        $this->actingAs($this->makeUser(['doctors.view', 'doctors.create', 'doctors.update', 'doctors.delete']))
            ->get(route('doctors.index'))->assertOk()
            ->assertSee('href="'.route('doctors.create').'"', false)
            ->assertSee('href="'.route('doctors.edit', $doctor).'"', false)
            ->assertSee('doc-delete-form', false)
            ->assertSee('id="mergeDoctor"', false);
    }

    public function test_list_shows_usage_including_merged_spellings_and_search_data(): void
    {
        $doctor = $this->doctor('طبيب أبو الاختبار', ['طبيب اختبار']);
        $this->makeRecord(['doctor' => 'طبيب أبو الاختبار']);
        $this->makeRecord(['doctor' => 'د طبيب ابو الاختبار ']);
        $this->makeRecord(['doctor' => 'طبيب  اختبار', 'archived' => 1]);
        $this->makeRecord(['doctor' => 'شخص آخر']);

        $response = $this->actingAs($this->makeSuperAdmin())->get(route('doctors.index'))->assertOk();

        $this->assertSame(3, $response->viewData('usage')[$doctor->id]);
        $response->assertSee('data-search="طبيب ابو الاختبار|طبيب اختبار"', false)
            ->assertSee('data-label="عدد الاستخدام">3</td>', false);
    }

    public function test_create_and_edit_pages_open(): void
    {
        $doctor = $this->doctor('محمد العديني', ['محمد عديني']);
        $this->actingAs($this->makeSuperAdmin());

        $this->get(route('doctors.create'))->assertOk()->assertSee('name="name"', false);
        $this->get(route('doctors.edit', $doctor))->assertOk()->assertSee('محمد العديني')
            ->assertSee('name="remove_aliases[]" value="محمد عديني"', false);
    }

    public function test_store_cleans_the_name_and_records_the_creator(): void
    {
        $user = $this->makeUser(['doctors.create']);

        $this->actingAs($user)->post(route('doctors.store'), ['name' => '  د.  خالد   الاختبار ', 'aliases' => ['غيره'], 'created_by' => 999])
            ->assertRedirect(route('doctors.index'))->assertSessionHas('success');

        $doctor = Doctor::sole();
        $this->assertSame('خالد الاختبار', $doctor->name);
        $this->assertSame($user->id, (int) $doctor->created_by);
        $this->assertEmpty($doctor->aliases);
        $this->assertTrue(Logs::where('type', 'create')->where('message', 'like', '%خالد الاختبار%')->exists());
    }

    public function test_store_rejects_empty_title_only_long_and_duplicate_names_in_arabic(): void
    {
        $this->doctor('أكرم أبو زعيتر', ['اكرم زعيتر']);
        $this->actingAs($this->makeSuperAdmin());

        $cases = [
            ['', 'اسم الطبيب مطلوب'],
            ['   ', 'اسم الطبيب مطلوب'],
            ['د.', 'اكتب اسم الطبيب وليس اللقب فقط'],
            [str_repeat('ا', 256), 'اسم الطبيب أطول من 255 حرفاً'],
            ['دكتور اكرم ابو زعيتر', 'هذا الاسم مستخدم للطبيب «أكرم أبو زعيتر»'],
            ['اكرم زعيتر', 'هذا الاسم مستخدم للطبيب «أكرم أبو زعيتر»'],
        ];
        foreach ($cases as [$name, $message]) {
            $this->post(route('doctors.store'), ['name' => $name])->assertSessionHasErrors(['name' => $message]);
        }

        $this->assertSame(1, Doctor::count());
    }

    public function test_rename_keeps_the_old_spelling_counted_and_never_writes_records(): void
    {
        $doctor = $this->doctor('سالم الاختبار');
        $this->makeRecord(['doctor' => 'د سالم الاختبار']);
        $before = $this->recordsSnapshot();

        $this->actingAs($this->makeUser(['doctors.update']))
            ->put(route('doctors.update', $doctor), ['name' => 'سالم محمد الاختبار'])
            ->assertRedirect(route('doctors.index'));

        $doctor->refresh();
        $this->assertSame('سالم محمد الاختبار', $doctor->name);
        $this->assertSame(['سالم الاختبار'], $doctor->aliases);
        $this->assertSame(1, Doctor::usageCounts()[$doctor->id]);
        $this->assertSame($before, $this->recordsSnapshot());
    }

    public function test_rename_to_the_same_normalised_form_or_to_an_own_spelling(): void
    {
        $doctor = $this->doctor('احمد الاختبار', ['احمد اختبار']);
        $this->actingAs($this->makeSuperAdmin());

        // همزة فقط: لا حاجة لصيغة قديمة
        $this->put(route('doctors.update', $doctor), ['name' => 'أحمد الاختبار'])->assertSessionHasNoErrors();
        $this->assertSame(['احمد اختبار'], $doctor->refresh()->aliases);

        // صيغة من صيغه تصير الاسم المعتمد
        $this->put(route('doctors.update', $doctor), ['name' => 'احمد اختبار'])->assertSessionHasNoErrors();
        $doctor->refresh();
        $this->assertSame('احمد اختبار', $doctor->name);
        $this->assertSame(['أحمد الاختبار'], $doctor->aliases);
    }

    public function test_edit_can_remove_a_merged_spelling(): void
    {
        $doctor = $this->doctor('طبيب أول', ['طبيب ثاني', 'طبيب ثالث']);

        $this->actingAs($this->makeSuperAdmin())
            ->put(route('doctors.update', $doctor), ['name' => 'طبيب أول', 'remove_aliases' => ['طبيب ثاني']])
            ->assertSessionHasNoErrors();

        $this->assertSame(['طبيب ثالث'], $doctor->refresh()->aliases);
        $this->assertNull(Doctor::findByName('طبيب ثاني'));
    }

    public function test_update_rejects_another_doctors_name_or_spelling(): void
    {
        $doctor = $this->doctor('طبيب أول');
        $this->doctor('طبيب ثاني', ['طبيب ثالث']);
        $this->actingAs($this->makeSuperAdmin());

        foreach (['طبيب ثاني', 'د طبيب ثالث'] as $name) {
            $this->put(route('doctors.update', $doctor), ['name' => $name])
                ->assertSessionHasErrors(['name' => 'هذا الاسم مستخدم للطبيب «طبيب ثاني». إذا كانا طبيباً واحداً استخدم زر الدمج']);
        }

        $this->assertSame('طبيب أول', $doctor->refresh()->name);
    }

    public function test_merge_moves_spellings_and_never_writes_records(): void
    {
        $target = $this->doctor('عوض الاختبار', ['عوض اختبار']);
        $source = $this->doctor('عوص الاختبار', ['عوص اختبار']);
        $this->makeRecord(['doctor' => 'عوص الاختبار']);
        $this->makeRecord(['doctor' => 'د عوص اختبار']);
        $this->makeRecord(['doctor' => 'عوض اختبار']);
        $before = $this->recordsSnapshot();

        $this->actingAs($this->makeUser(['doctors.update']))
            ->post(route('doctors.merge'), ['source_id' => $source->id, 'target_id' => $target->id])
            ->assertRedirect(route('doctors.index'))->assertSessionHas('success');

        $this->assertNull(Doctor::find($source->id));
        $this->assertEqualsCanonicalizing(['عوض اختبار', 'عوص الاختبار', 'عوص اختبار'], $target->refresh()->aliases);
        $this->assertSame(3, Doctor::usageCounts()[$target->id]);
        $this->assertSame($before, $this->recordsSnapshot());
    }

    public function test_merge_validation_messages_are_arabic(): void
    {
        $doctor = $this->doctor('طبيب أول');
        $this->actingAs($this->makeSuperAdmin());

        $this->post(route('doctors.merge'), [])->assertSessionHasErrors([
            'source_id' => 'حدد الطبيب المراد دمجه',
            'target_id' => 'اختر الطبيب الذي تريد الدمج فيه',
        ]);
        $this->post(route('doctors.merge'), ['source_id' => $doctor->id, 'target_id' => $doctor->id])
            ->assertSessionHasErrors(['target_id' => 'لا يمكن دمج الطبيب في نفسه']);
        $this->post(route('doctors.merge'), ['source_id' => $doctor->id, 'target_id' => $doctor->id + 1000])
            ->assertSessionHasErrors(['target_id' => 'الطبيب المختار للدمج فيه غير موجود، ربما حُذف أو دُمج من قبل']);

        $this->assertSame(1, Doctor::count());
    }

    public function test_delete_removes_the_doctor_and_never_writes_records(): void
    {
        $doctor = $this->doctor('طبيب للحذف');
        $this->makeRecord(['doctor' => 'طبيب للحذف']);
        $before = $this->recordsSnapshot();

        $this->actingAs($this->makeUser(['doctors.delete']))->delete(route('doctors.destroy', $doctor))
            ->assertRedirect(route('doctors.index'))->assertSessionHas('success');

        $this->assertSame(0, Doctor::count());
        $this->assertSame($before, $this->recordsSnapshot());
        $this->assertTrue(Logs::where('type', 'delete')->where('message', 'like', '%طبيب للحذف%')->exists());
    }

    private function doctor(string $name, array $aliases = []): Doctor
    {
        return Doctor::create(['name' => $name, 'aliases' => $aliases]);
    }

    /** كل صفوف records كما هي، للتأكد أن عمليات الأطباء لا تكتب فيها. */
    private function recordsSnapshot(): array
    {
        return DB::table('records')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    }
}
