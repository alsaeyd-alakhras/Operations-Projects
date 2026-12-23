<?php

namespace Tests\Feature;

use App\Exports\RecordsExport;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Testing\TestResponse;
use Maatwebsite\Excel\Facades\Excel;
use Tests\TestCase;

class RecordAllPageTest extends TestCase
{
    use DatabaseTransactions;

    private const MARK = 'zzالكل';

    public function test_the_page_opens_with_its_tab_and_columns(): void
    {
        $user = $this->makeUser(['records.view', 'records.archive']);

        $this->actingAs($user)->get(route('records.all'))->assertOk()
            ->assertSee('data-stage="all"', false)->assertSee('data-col="page_stage"', false)->assertSee('data-col="closure_reason"', false)
            ->assertDontSee('data-col="archive_state"', false)
            ->assertDontSee('rec-search-panel', false);
        $this->actingAs($user)->get(route('records.index'))->assertOk()
            ->assertSee(route('records.all'), false)->assertDontSee('data-col="page_stage"', false);
    }

    public function test_it_lists_every_stage_and_filters_by_page_and_archive_state(): void
    {
        $this->cases();
        $user = $this->makeUser(['records.view', 'records.archive']);

        $this->assertStages(['done', 'new', 'archived'], $this->rows($user));
        $this->assertStages(['done', 'new'], $this->rows($user, ['archive_state' => ['values' => ['0']]]));
        $this->assertStages(['archived'], $this->rows($user, ['archive_state' => ['values' => ['1']]]));
        $this->assertStages(['done'], $this->rows($user, ['page_stage' => ['values' => ['done', "x' OR 1=1"]]]));

        $counts = $this->actingAs($user)->getJson(route('records.stageCounts'))->json('counts');
        $this->assertSame('all', array_key_last($counts));
        // «الكل» بحد العرض الافتراضي، أما «تمت» و«مكتملة» فبعددهما الكامل لكل السنوات
        $this->assertSame(array_sum(\App\Models\Record::stageCounts(\App\Models\Record::query()->recent())), $counts['all']);
    }

    public function test_archived_cases_need_the_archive_ability(): void
    {
        $this->cases();
        $user = $this->makeUser(['records.view']);

        $this->assertStages(['done', 'new'], $this->rows($user));
        $this->assertStages([], $this->rows($user, ['archive_state' => ['values' => ['1']]]));
        $options = $this->actingAs($user)->getJson(route('records.filterOptions', ['stage' => 'all', 'column' => 'name', 'q' => self::MARK]))->assertOk()->json('values');
        $this->assertCount(2, $options);
    }

    public function test_export_carries_the_two_columns_and_respects_the_archive_ability(): void
    {
        $this->cases();
        $user = $this->makeUser(['records.view', 'records.exportexcel']);
        Excel::fake();
        Excel::matchByRegex();

        $this->actingAs($user)->post(route('records.export'), ['stage' => 'all', 'q' => self::MARK, 'filters' => '{}'])->assertOk();

        Excel::assertDownloaded('/xlsx$/', function (RecordsExport $export) {
            $headings = $export->headings();
            $rows = $export->array();
            $page = array_search('الصفحة', $headings, true);

            // «سبب الإغلاق» حل محل «الأرشفة»، ولا يظهر لمن لا يرى المغلقة
            return ! in_array('الأرشفة', $headings, true)
                && ! in_array('سبب الإغلاق', $headings, true)
                && array_column($rows, $page) === [Record::STAGES['done'], Record::STAGES['new']];
        });
    }

    public function test_a_restricted_column_profile_keeps_the_two_columns_filterable(): void
    {
        $branchId = \App\Models\Branch::create(['name' => self::MARK])->id;
        $this->cases(['branch_id' => $branchId]);
        $this->makeRecord(['name' => self::MARK.' فرع آخر']);
        $branchUser = $this->makeUser(['records.view', 'records.archive'], ['branch_id' => $branchId]);

        $this->assertStages(['done', 'new', 'archived'], $this->rows($branchUser));
        $this->assertStages(['done'], $this->rows($branchUser, ['page_stage' => ['values' => ['done']]]));
        $this->assertStages(['archived'], $this->rows($branchUser, ['archive_state' => ['values' => ['1']]]));
    }

    private function cases(array $extra = []): void
    {
        foreach ([['done' => 1], ['done' => 0], ['archived' => 1]] as $i => $state) {
            $this->makeRecord($extra + $state + ['name' => self::MARK.' '.$i, 'date' => '2020-01-0'.($i + 1)]);
        }
    }

    private function rows(User $user, array $filters = []): TestResponse
    {
        return $this->actingAs($user)->getJson(
            route('records.all', ['draw' => 1, 'start' => 0, 'length' => 100, 'q' => self::MARK, 'filters' => json_encode($filters)]),
            ['X-Requested-With' => 'XMLHttpRequest'],
        )->assertOk();
    }

    private function assertStages(array $expected, TestResponse $response): void
    {
        $this->assertSame($expected, array_column(array_column($response->json('data'), 'flags'), 'stage'));
    }
}
