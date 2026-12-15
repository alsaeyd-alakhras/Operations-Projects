<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

/** خطة 2.7: جدول الممولين وفلاتره، الطباعة والتصدير، أرقام بدون ممول، وحماية الرقم. */
class FinancierPageTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = $this->makeSuperAdmin();
        // القاعدة فارغة داخل المعاملة حتى تكون الأعداد دقيقة
        DB::table('financiers')->delete();
        DB::table('records')->delete();
    }

    public function test_rows_carry_the_registered_and_done_counts_and_the_incomplete_flag(): void
    {
        $this->seedFinanciers();

        $json = $this->table()->assertOk()->json();

        $this->assertSame(['9', '10', '100'], array_column($json['data'], 'financier_number'));
        $this->assertSame([3, 0, 1], array_column($json['data'], 'registered_cases'));
        $this->assertSame([2, 0, 0], array_column($json['data'], 'done_cases'));
        $this->assertSame([false, true, false], array_column($json['data'], 'incomplete'));
        $this->assertSame(3, $json['count']);
        $this->assertEquals(['amount_ils' => 1500.5, 'number_cases' => 12, 'registered_cases' => 4, 'done_cases' => 2], $json['totals']);
    }

    public function test_archive_tab_shows_archived_financiers_only(): void
    {
        $this->seedFinanciers();

        $json = $this->table(['archive' => 1])->json();

        $this->assertSame(['11'], array_column($json['data'], 'financier_number'));
        $this->assertEquals(['amount_ils' => 70, 'number_cases' => 7, 'registered_cases' => 1, 'done_cases' => 1], $json['totals']);
    }

    public function test_column_filters_work_like_excel(): void
    {
        $this->seedFinanciers();

        $cases = [
            [['financier_number' => ['values' => ['9', '100']]], ['9', '100']],
            [['name' => ['contains' => 'احمد']], ['9']],          // أ/ا
            [['name' => ['contains' => 'الامه']], ['100']],       // ة/ه
            [['name' => ['values' => ['مؤسسة جديدة']]], ['10']],
            [['stage' => ['empty' => true]], ['10']],
            [['stage' => ['nonempty' => true]], ['9', '100']],
            [['stage' => ['values' => ['أولى'], 'empty' => true]], ['9', '10']],
            [['maneger_name' => ['empty' => true]], ['10', '100']],
            [['amount_ils' => ['values' => ['1000.00']]], ['9']],
            [['amount_ils' => ['values' => ['0.00']]], []],
            [['amount_ils' => ['empty' => true]], ['10']],
            [['amount_ils' => ['nonempty' => true]], ['9', '100']],
            [['amount_ils' => ['contains' => '500.5']], ['100']],
            [['number_cases' => ['values' => ['0']]], ['100']],   // الصفر ليس فارغاً
            [['number_cases' => ['empty' => true]], ['10']],
            [['registered_cases' => ['values' => ['0']]], ['10']],
            [['registered_cases' => ['values' => ['3', '1']]], ['9', '100']],
            [['done_cases' => ['values' => ['2']]], ['9']],
            [['completion_project' => ['values' => ['1']]], ['9']],
            [['completion_project' => ['values' => ['0']]], ['10', '100']],
            [['push_project' => ['values' => ['1']]], ['100']],
            [['project_distribution' => ['values' => ['1']]], ['9']],
            [['project_archive' => ['values' => ['1']]], []],
            // بين الأعمدة AND
            [['completion_project' => ['values' => ['0']], 'stage' => ['nonempty' => true]], ['100']],
            // مفاتيح وقيم غير معروفة تُتجاهل
            [['id' => ['values' => ['1']], 'amount_ils' => ['values' => ['abc']]], ['9', '10', '100']],
        ];

        foreach ($cases as [$filters, $expected]) {
            $json = $this->table(['filters' => json_encode($filters)])->assertOk()->json();
            $label = json_encode($filters, JSON_UNESCAPED_UNICODE);
            $this->assertSame($expected, array_column($json['data'], 'financier_number'), $label);
            $this->assertSame(count($expected), $json['count'], $label);
        }
    }

    public function test_general_search_covers_the_text_columns_and_totals_follow_it(): void
    {
        $this->seedFinanciers();

        foreach (['احمد' => ['9'], 'ثانيه' => ['100'], 'مدير الاول' => ['9'], '500.50' => ['100'], '10' => ['9', '10', '100'], '%' => []] as $term => $expected) {
            $json = $this->table(['q' => (string) $term])->assertOk()->json();
            $this->assertSame($expected, array_column($json['data'], 'financier_number'), (string) $term);
        }

        $this->assertEquals(1000, $this->table(['q' => 'احمد'])->json('totals.amount_ils'));
    }

    public function test_paging_returns_one_page_and_totals_of_all_matches(): void
    {
        $this->seedFinanciers();

        $json = $this->table(['start' => 1, 'length' => 1])->json();

        $this->assertSame(['10'], array_column($json['data'], 'financier_number'));
        $this->assertSame(3, $json['recordsFiltered']);
        $this->assertSame(12, $json['totals']['number_cases']);
    }

    public function test_filter_options_follow_the_other_filters_and_the_tab(): void
    {
        $this->seedFinanciers();
        $options = fn (string $column, array $query = []) => $this->actingAs($this->admin)
            ->getJson(route('financiers.filterOptions', $query + ['column' => $column]))->assertOk()->json('values');

        $this->assertSame(['9', '10', '100'], $options('financier_number'));
        $this->assertSame(['11'], $options('financier_number', ['archived' => 1]));
        $this->assertEquals(['0', '1', '3'], $options('registered_cases'));
        $this->assertSame(['500.50', '1000.00'], $options('amount_ils'));
        $this->assertSame(['0', '12'], array_map('strval', $options('number_cases')));
        $this->assertSame(['أولى', 'ثانية'], $options('stage'));
        $this->assertSame(['مؤسسة أحمد'], $options('name', ['q' => 'احمد']));
        // فلتر العمود نفسه لا يضيق قائمته، وفلاتر غيره تضيقها
        $filters = json_encode(['stage' => ['values' => ['أولى']]]);
        $this->assertSame(['أولى', 'ثانية'], $options('stage', ['filters' => $filters]));
        $this->assertSame(['9'], $options('financier_number', ['filters' => $filters]));
        $this->assertSame([], $options('completion_project'));
        $this->assertSame([], $options('id'));
    }

    public function test_branch_user_counts_only_the_cases_of_that_branch(): void
    {
        $this->seedFinanciers();
        $branch = Branch::create(['name' => 'فرع الأعداد']);
        $this->makeRecord(['financier_number' => '9', 'branch_id' => $branch->id, 'done' => 1]);
        $user = $this->makeUser(['financiers.view'], ['branch_id' => $branch->id]);

        $json = $this->table([], $user)->json();

        $this->assertSame([1, 0, 0], array_column($json['data'], 'registered_cases'));
        $this->assertSame(1, $json['totals']['done_cases']);
    }

    public function test_print_and_export_use_the_current_filter(): void
    {
        $this->seedFinanciers();
        $filters = json_encode(['completion_project' => ['values' => ['0']]]);

        PDF::shouldReceive('loadView')->once()->withArgs(function ($view, $data) {
            $this->assertSame('dashboard.reports.financiers', $view);
            $this->assertSame(['100'], $data['financiers']->pluck('financier_number')->all());
            $this->assertEquals(500.5, $data['totals']['amount_ils']);
            $html = view($view, $data)->render();
            $this->assertStringContainsString('الحالات <br> المسجلة', $html);
            $this->assertStringContainsString('500.50', $html);

            return true;
        })->andReturn(new class
        {
            public function stream()
            {
                return response('pdf');
            }
        });
        $this->actingAs($this->admin)->post(route('financiers.print'), ['type' => 'all', 'filters' => $filters, 'q' => 'ثانية', 'archived' => 0])->assertOk();

        $response = $this->actingAs($this->admin)->post(route('financiers.export'), ['filters' => $filters, 'archived' => 0])->assertOk();
        $sheet = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet();
        $rows = $sheet->toArray(null, false, false);

        $this->assertTrue($sheet->getRightToLeft());
        $this->assertCount(4, $rows); // العناوين + ممولان + المجموع
        $this->assertEquals([10, 100], [$rows[1][1], $rows[2][1]]);
        $this->assertSame('بيانات ناقصة', $rows[1][13]);
        $this->assertSame('المجموع', $rows[3][2]);
        $this->assertEquals([500.5, 0, 1, 0], array_slice($rows[3], 5, 4));
    }

    public function test_export_keeps_a_formula_like_name_as_text(): void
    {
        $this->financier('5', ['name' => '=1+1']);

        $response = $this->actingAs($this->admin)->post(route('financiers.export'))->assertOk();
        $cell = IOFactory::load($response->baseResponse->getFile()->getPathname())->getActiveSheet()->getCell('C2');

        $this->assertSame('=1+1', $cell->getValue());
        $this->assertSame('s', $cell->getDataType());
    }

    public function test_reports_are_generated_by_mpdf(): void
    {
        $this->seedFinanciers();

        foreach ([['type' => 'all'], ['type' => 'single', 'id' => Financier::where('financier_number', '9')->value('id')]] as $form) {
            // mPDF يرسل الملف مباشرة إلى المخرجات
            ob_start();
            try {
                $this->actingAs($this->admin)->post(route('financiers.print'), $form)->assertOk();
            } finally {
                $output = ob_get_clean();
            }
            $this->assertStringStartsWith('%PDF', $output);
        }
    }

    public function test_single_report_hides_the_columns_outside_the_users_profile(): void
    {
        $this->seedFinanciers();
        $branch = Branch::create(['name' => 'فرع التقرير']);
        $this->makeRecord(['financier_number' => '9', 'branch_id' => $branch->id, 'name' => 'مريض الفرع', 'patient_ID' => '912345678']);
        $user = $this->makeUser(['financiers.print', 'records.view'], ['branch_id' => $branch->id]);
        $allowed = $user->allowedRecordColumns();

        PDF::shouldReceive('loadView')->once()->withArgs(function ($view, $data) use ($allowed) {
            $this->assertSame(['مريض الفرع'], collect($data['records'])->pluck('name')->all());
            if (! in_array('patient_ID', $allowed, true)) {
                $this->assertNull($data['records'][0]['patient_ID']);
            }
            $this->assertStringContainsString('مريض الفرع', view($view, $data)->render());

            return true;
        })->andReturn(new class
        {
            public function stream()
            {
                return response('pdf');
            }
        });

        $this->actingAs($user)->post(route('financiers.print'), ['type' => 'single', 'id' => Financier::where('financier_number', '9')->value('id')])->assertOk();
    }

    public function test_editing_an_archived_financier_keeps_it_archived(): void
    {
        $financier = $this->financier('20', ['archive' => 1]);

        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '20', 'name' => 'بعد التعديل']))
            ->assertRedirect(route('financiers.index', ['archive' => 1]));

        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'name' => 'بعد التعديل', 'archive' => 1]);

        // ولا يقبل التعديل علم الأرشفة
        $this->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '20', 'archive' => 0]));
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'archive' => 1]);
    }

    public function test_the_archive_flag_is_ignored_on_create(): void
    {
        $this->actingAs($this->makeUser(['financiers.create']))
            ->post(route('financiers.store'), $this->form(['financier_number' => 30, 'archive' => 1, 'push_project' => 'on']))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('financiers', ['financier_number' => '30', 'archive' => 0, 'push_project' => 1, 'completion_project' => 0]);
    }

    public function test_archive_and_restore_return_to_the_same_tab(): void
    {
        $financier = $this->financier('31');

        $this->actingAs($this->admin)->post(route('financiers.archive'), ['id' => $financier->id])->assertRedirect(route('financiers.index'));
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'archive' => 1]);
        $this->post(route('financiers.archive'), ['id' => $financier->id])->assertRedirect(route('financiers.index', ['archive' => 1]));
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'archive' => 0]);
    }

    public function test_a_number_linked_to_records_cannot_be_changed(): void
    {
        $financier = $this->financier('40');
        $record = $this->makeRecord(['financier_number' => '40']);
        $before = (array) DB::table('records')->find($record->id);

        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form(['financier_number' => 41]))
            ->assertSessionHasErrors('financier_number');
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '40', 'name' => 'ممول']);

        // باقي الحقول تُعدل والرقم كما هو
        $this->put(route('financiers.update', $financier->id), $this->form(['financier_number' => '40', 'name' => 'معدل']))->assertSessionHasNoErrors();
        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '40', 'name' => 'معدل']);
        $this->assertSame($before, (array) DB::table('records')->find($record->id));

        $this->get(route('financiers.edit', $financier->id))->assertOk()->assertSee('readonly', false)->assertDontSee('fin-number-check');
    }

    public function test_an_unlinked_number_can_be_changed_to_a_free_one(): void
    {
        $financier = $this->financier('50');
        $this->financier('51');

        $this->actingAs($this->admin)->put(route('financiers.update', $financier->id), $this->form(['financier_number' => 51]))
            ->assertSessionHasErrors('financier_number');
        $this->put(route('financiers.update', $financier->id), $this->form(['financier_number' => 52]))->assertSessionHasNoErrors();

        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'financier_number' => '52']);
    }

    public function test_create_form_suggests_the_next_number_across_both_tables(): void
    {
        $this->financier('60');
        $this->makeRecord(['financier_number' => '1075']);

        $this->actingAs($this->admin)->get(route('financiers.create'))->assertOk()->assertSee('value="1076"', false);

        $check = fn (array $query) => $this->getJson(route('financiers.checkNumber', $query))->assertOk()->json();
        $this->assertSame(['suggested' => 1076, 'number' => '1075', 'exists' => false, 'records_count' => 1], $check(['number' => 1075]));
        $this->assertTrue($check(['number' => 60])['exists']);
        $this->assertFalse($check(['number' => 60, 'except' => Financier::where('financier_number', '60')->value('id')])['exists']);
        $this->assertSame(0, $check([])['records_count']);
    }

    public function test_numbers_without_a_financier_are_listed_with_their_counts(): void
    {
        $this->seedFinanciers();
        $this->makeRecord(['financier_number' => '50', 'done' => 1, 'date' => '2024-01-05']);
        $this->makeRecord(['financier_number' => '50', 'date' => '2025-02-06']);
        $this->makeRecord(['financier_number' => '51']);
        $this->makeRecord(['financier_number' => null]);
        $this->makeRecord(['financier_number' => '']);

        $response = $this->actingAs($this->admin)->get(route('financiers.orphans'))->assertOk();
        $orphans = $response->viewData('orphans');

        $this->assertSame(['50', '51'], $orphans->pluck('financier_number')->all());
        $this->assertEquals([2, 1], [$orphans[0]->registered, $orphans[0]->done_count]);
        $this->assertSame(['current' => 3, 'archived' => 1, 'orphans' => 2], $response->viewData('tabCounts'));
        $response->assertSee('2024-01-05')->assertSee('fin-orphan-add', false);

        $this->actingAs($this->makeUser(['financiers.view']))->get(route('financiers.orphans'))->assertOk()->assertDontSee('fin-orphan-add', false);
    }

    public function test_adding_an_orphan_number_creates_a_financier_and_leaves_records_untouched(): void
    {
        $this->makeRecord(['financier_number' => '80']);
        $this->makeRecord(['financier_number' => '80', 'done' => 1]);
        $before = DB::table('records')->orderBy('id')->get()->toJson();

        $this->actingAs($this->admin)->post(route('financiers.orphans.store'), ['financier_number' => '80', 'name' => 'ممول الثمانين', 'archive' => 1, 'amount_ils' => 99])
            ->assertRedirect(route('financiers.orphans'))->assertSessionHasNoErrors();

        $financier = Financier::where('financier_number', '80')->sole();
        $this->assertSame(['ممول الثمانين', null, null, null, 0], [$financier->name, $financier->stage, $financier->amount_ils, $financier->number_cases, (int) $financier->archive]);
        $this->assertTrue($financier->isIncomplete());
        $this->assertSame($before, DB::table('records')->orderBy('id')->get()->toJson());
        $this->assertSame(1, DB::table('financiers')->count());

        // مكرر، أو رقم لا سجلات له، أو بدون اسم
        foreach ([['financier_number' => '80', 'name' => 'x'], ['financier_number' => '81', 'name' => 'x'], ['financier_number' => '80']] as $form) {
            $this->post(route('financiers.orphans.store'), $form)->assertSessionHasErrors();
        }
        $this->assertSame(1, DB::table('financiers')->count());
    }

    public function test_no_financier_action_writes_to_records(): void
    {
        $financier = $this->financier('90');
        $this->makeRecord(['financier_number' => '90']);
        $before = DB::table('records')->get()->toJson();

        $this->actingAs($this->admin)->post(route('financiers.archive'), ['id' => $financier->id]);
        $this->delete(route('financiers.destroy', $financier->id))->assertSessionHas('danger');

        // المرتبط بسجلات لا يُحذف (الحذف يقطع الربط)، وغير المرتبط يُحذف
        $this->assertDatabaseHas('financiers', ['id' => $financier->id]);
        $unused = $this->financier('91');
        $this->delete(route('financiers.destroy', $unused->id));
        $this->assertDatabaseMissing('financiers', ['id' => $unused->id]);
        $this->assertSame($before, DB::table('records')->get()->toJson());
        $this->assertSame(1, Record::count());
    }

    /** ثلاثة حاليين (9 مكتمل، 10 ناقص، 100) وواحد مؤرشف (11). */
    private function seedFinanciers(): void
    {
        $this->financier('100', ['name' => 'جمعية الأمة', 'stage' => 'ثانية', 'amount_ils' => 500.5, 'number_cases' => 0, 'push_project' => 1]);
        $this->financier('9', ['name' => 'مؤسسة أحمد', 'stage' => 'أولى', 'maneger_name' => 'مدير الأول', 'amount_ils' => 1000, 'number_cases' => 12, 'completion_project' => 1, 'project_distribution' => 1]);
        Financier::create(['financier_number' => '10', 'name' => 'مؤسسة جديدة']);
        $this->financier('11', ['archive' => 1, 'amount_ils' => 70, 'number_cases' => 7]);

        foreach ([['9', 1, 0], ['9', 1, 1], ['9', 0, 0], ['100', 0, 0], ['11', 1, 1]] as [$number, $done, $archived]) {
            $record = $this->makeRecord(['financier_number' => $number, 'done' => $done]);
            DB::table('records')->where('id', $record->id)->update(['archived' => $archived]);
        }
    }

    private function financier(string $number, array $attributes = []): Financier
    {
        return Financier::create($attributes + ['financier_number' => $number, 'name' => 'ممول', 'stage' => 'أولى', 'amount_ils' => 10, 'number_cases' => 1]);
    }

    private function form(array $attributes = []): array
    {
        return $attributes + ['name' => 'ممول', 'stage' => 'أولى', 'amount_ils' => 5, 'number_cases' => 2];
    }

    private function table(array $query = [], ?User $user = null)
    {
        return $this->actingAs($user ?? $this->admin)
            ->getJson(route('financiers.index', $query), ['X-Requested-With' => 'XMLHttpRequest']);
    }
}
