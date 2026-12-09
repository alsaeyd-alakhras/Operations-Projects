<?php

namespace Tests\Feature;

use App\Exports\RecordsExport;
use App\Models\Record;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Maatwebsite\Excel\Facades\Excel;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** حقل «خاص»: مخفي افتراضياً (config records.show_private)، وقيمه القديمة لا تُمس. */
class RecordPrivateFieldTest extends TestCase
{
    use BuildsRecordRequests, DatabaseTransactions;

    private const ABILITIES = ['records.view', 'records.create', 'records.update', 'records.date', 'records.financial', 'records.exportexcel'];

    public function test_hidden_by_default_everywhere(): void
    {
        $user = $this->makeUser(self::ABILITIES);
        $this->makeRecord(['name' => 'zz خاص', 'private' => 50]);

        $this->actingAs($user)->get(route('records.index'))->assertOk()
            ->assertDontSee('data-col="private"', false)->assertDontSee('total_private', false)->assertDontSee('name="private"', false);
        $this->assertFalse($this->pageConfig($user, route('records.index'))['showPrivate']);

        $columns = $this->ajaxAs($user)->get(route('records.filterOptions', ['column' => 'private']))->assertOk()->json('values');
        $this->assertSame([], $columns);

        Excel::fake();
        Excel::matchByRegex();
        $this->actingAs($user)->post(route('records.export'), ['stage' => 'new', 'q' => 'zz خاص', 'filters' => '{}'])->assertOk();
        Excel::assertDownloaded('/xlsx$/', fn (RecordsExport $export) => ! in_array('خاص', $export->headings(), true) && count($export->array()) === 1);

        $this->actingAs($this->makeSuperAdmin())->get(route('column-profiles.create'))->assertOk()->assertDontSee('col-private', false);
    }

    public function test_a_new_record_gets_zero_and_a_sent_value_is_ignored(): void
    {
        $user = $this->makeUser(self::ABILITIES);

        $id = $this->ajaxAs($user)->post(route('records.store'), $this->strictPayload(['private' => 99, 'branch_id' => $this->branch()->id]))->assertOk()->json('record_id');

        $this->assertSame(0, (int) Record::findOrFail($id)->private);
    }

    public function test_old_values_survive_edits_and_stay_in_the_data(): void
    {
        $user = $this->makeUser(self::ABILITIES);
        $record = $this->fullRecord(['done' => 0, 'private' => 50]);

        $this->updateRecord($user, $record, $this->requiredPayload(['private' => 7]))->assertOk();

        $this->assertRecordHas($record, ['private' => 50]);
    }

    public function test_it_comes_back_when_enabled(): void
    {
        config(['records.show_private' => true]);
        $user = $this->makeUser(self::ABILITIES);
        $record = $this->fullRecord(['done' => 0, 'private' => 50]);

        $this->actingAs($user)->get(route('records.index'))->assertOk()
            ->assertSee('data-col="private"', false)->assertSee('name="private"', false);
        $this->updateRecord($user, $record, $this->requiredPayload(['private' => 7]))->assertOk();
        $this->assertRecordHas($record, ['private' => 7]);

        Excel::fake();
        Excel::matchByRegex();
        $this->actingAs($user)->post(route('records.export'), ['stage' => 'new', 'filters' => '{}'])->assertOk();
        Excel::assertDownloaded('/xlsx$/', fn (RecordsExport $export) => in_array('خاص', $export->headings(), true));
    }
}
