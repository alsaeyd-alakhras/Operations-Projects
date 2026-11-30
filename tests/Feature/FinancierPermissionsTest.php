<?php

namespace Tests\Feature;

use App\Models\Financier;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Maatwebsite\Excel\Facades\Excel;
use Mccarlosen\LaravelMpdf\Facades\LaravelMpdf as PDF;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** 0-أ.4: كل عمليات الممولين بصلاحياتها. */
class FinancierPermissionsTest extends TestCase
{
    use DatabaseTransactions;

    /** العملية => [الصلاحية المطلوبة، الحالة المتوقعة معها] */
    public static function actions(): array
    {
        return [
            'index' => ['index', 'financiers.view', 200],
            'create form' => ['create', 'financiers.create', 200],
            'store' => ['store', 'financiers.create', 302],
            'edit form' => ['edit', 'financiers.update', 200],
            'update' => ['update', 'financiers.update', 302],
            'archive' => ['archive', 'financiers.update', 302],
            'destroy' => ['destroy', 'financiers.delete', 302],
            'print all' => ['printAll', 'financiers.print', 200],
            'print single' => ['printSingle', 'financiers.print', 200],
            'table data' => ['data', 'financiers.view', 200],
            'filter options' => ['filterOptions', 'financiers.view', 200],
            'export' => ['export', 'financiers.print', 200],
            'orphans' => ['orphans', 'financiers.view', 200],
            'add orphan' => ['storeOrphan', 'financiers.create', 302],
        ];
    }

    #[DataProvider('actions')]
    public function test_action_is_forbidden_without_its_ability(string $action, string $ability): void
    {
        $financier = $this->financier();
        // كل صلاحيات الممولين الأخرى لا تكفي
        $others = array_diff(['financiers.view', 'financiers.create', 'financiers.update', 'financiers.delete', 'financiers.print'], [$ability]);
        PDF::shouldReceive('loadView')->never();
        $this->makeRecord(['financier_number' => '987001']);

        foreach ([$this->makeUser($others), $this->makeUser([], ['branch_id' => \App\Models\Branch::create(['name' => 'فرع الممولين'])->id])] as $user) {
            $this->perform($action, $user, $financier)->assertForbidden();
        }

        $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'name' => 'ممول قائم', 'archive' => 0]);
        $this->assertDatabaseMissing('financiers', ['name' => 'ممول جديد']);
        $this->assertDatabaseCount('logs', 0);
    }

    #[DataProvider('actions')]
    public function test_action_is_allowed_with_its_ability(string $action, string $ability, int $status): void
    {
        PDF::shouldReceive('loadView')->andReturn(new class
        {
            public function stream()
            {
                return response('pdf');
            }
        });

        Excel::fake();

        // تقرير حالات ممول واحد يحتاج معه عرض السجلات
        $abilities = $action === 'printSingle' ? [$ability, 'records.view'] : [$ability];

        foreach ([$this->makeUser($abilities), $this->makeSuperAdmin()] as $index => $user) {
            $financier = $this->financier($index);
            $this->makeRecord(['financier_number' => (string) (987001 + $index)]);
            $this->perform($action, $user, $financier, $index)->assertStatus($status);

            match ($action) {
                'store' => $this->assertDatabaseHas('financiers', ['name' => 'ممول جديد', 'financier_number' => (string) (9500 + $index)]),
                'update' => $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'name' => 'ممول معدل']),
                'archive' => $this->assertDatabaseHas('financiers', ['id' => $financier->id, 'archive' => 1]),
                'destroy' => $this->assertDatabaseMissing('financiers', ['id' => $financier->id]),
                'storeOrphan' => $this->assertDatabaseHas('financiers', ['financier_number' => (string) (987001 + $index), 'name' => 'ممول من السجلات']),
                default => null,
            };
        }
    }

    public function test_number_check_needs_the_create_or_update_ability(): void
    {
        $url = route('financiers.checkNumber', ['number' => 5]);

        $this->actingAs($this->makeUser(['financiers.view', 'financiers.delete', 'financiers.print']))->getJson($url)->assertForbidden();
        foreach (['financiers.create', 'financiers.update'] as $ability) {
            $this->actingAs($this->makeUser([$ability]))->getJson($url)->assertOk();
        }
    }

    public function test_row_actions_and_toolbar_follow_the_abilities(): void
    {
        $forms = ['finDeleteForm', 'finArchiveForm', 'finPrintSingleForm', 'exportExcelForm', 'print-report', route('financiers.create')];
        $html = $this->actingAs($this->makeUser(['financiers.view']))->get(route('financiers.index'))->assertOk()->getContent();
        foreach ($forms as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }

        $html = $this->actingAs($this->makeSuperAdmin())->get(route('financiers.index'))->assertOk()->getContent();
        foreach ($forms as $needle) {
            $this->assertStringContainsString($needle, $html);
        }
    }

    public function test_archive_button_is_hidden_without_the_update_ability(): void
    {
        $this->financier();
        $archiveForm = 'action="'.route('financiers.archive').'"';

        foreach ([[], ['archive' => 1]] as $query) {
            $this->financier(1, ['archive' => isset($query['archive']) ? 1 : 0]);
            $this->actingAs($this->makeUser(['financiers.view']))->get(route('financiers.index', $query))->assertOk()->assertDontSee($archiveForm, false);
            $this->actingAs($this->makeUser(['financiers.view', 'financiers.update']))->get(route('financiers.index', $query))->assertOk()->assertSee($archiveForm, false);
        }
    }

    private function financier(int $index = 0, array $attributes = []): Financier
    {
        return Financier::create($attributes + ['financier_number' => (string) (9000 + random_int(1, 400) + $index * 500), 'name' => 'ممول قائم', 'stage' => 'أولى', 'amount_ils' => 10, 'number_cases' => 1, 'archive' => 0]);
    }

    private function perform(string $action, User $user, Financier $financier, int $index = 0)
    {
        $this->actingAs($user);
        $form = ['financier_number' => 9500 + $index, 'name' => 'ممول جديد', 'stage' => 'أولى', 'amount_ils' => 5, 'number_cases' => 2];

        return match ($action) {
            'index' => $this->get(route('financiers.index')),
            'create' => $this->get(route('financiers.create')),
            'store' => $this->post(route('financiers.store'), $form),
            'edit' => $this->get(route('financiers.edit', $financier->id)),
            'update' => $this->put(route('financiers.update', $financier->id), ['name' => 'ممول معدل', 'financier_number' => $financier->financier_number] + $form),
            'archive' => $this->post(route('financiers.archive'), ['id' => $financier->id]),
            'destroy' => $this->delete(route('financiers.destroy', $financier->id)),
            'printAll' => $this->post(route('financiers.print'), ['type' => 'all']),
            'printSingle' => $this->post(route('financiers.print'), ['type' => 'single', 'id' => $financier->id]),
            'data' => $this->getJson(route('financiers.index'), ['X-Requested-With' => 'XMLHttpRequest']),
            'filterOptions' => $this->getJson(route('financiers.filterOptions', ['column' => 'name'])),
            'export' => $this->post(route('financiers.export')),
            'orphans' => $this->get(route('financiers.orphans')),
            'storeOrphan' => $this->post(route('financiers.orphans.store'), ['financier_number' => (string) (987001 + $index), 'name' => 'ممول من السجلات']),
        };
    }
}
