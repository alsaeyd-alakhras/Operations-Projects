<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** المالك: A. */
class WorkflowStubsTest extends TestCase
{
    use AssertsStubRoutes, BuildsRecordRequests, DatabaseTransactions;

    public function test_stage_pages_and_done_actions_are_not_built_yet(): void
    {
        $record = $this->fullRecord();

        $this->assertStubRoutes([
            ['get', 'records.nomination'], ['get', 'records.done'], ['get', 'records.rejected'], ['get', 'records.stageCounts'],
            ['post', 'records.markDone', $record->id], ['delete', 'records.unmarkDone', $record->id],
        ]);
        $this->assertRecordHas($record, ['done' => 1]);
        $this->assertNotLinked(['records.nomination', 'records.done', 'records.rejected', 'doctors.index']);
    }
}
