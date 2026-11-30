<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\Concerns\BuildsRecordRequests;
use Tests\TestCase;

/** المالك: E. */
class ConsentStubsTest extends TestCase
{
    use AssertsStubRoutes, BuildsRecordRequests, DatabaseTransactions;

    public function test_consent_routes_are_not_built_yet(): void
    {
        $record = $this->fullRecord();

        $this->assertStubRoutes([['get', 'records.consent.show', $record->id], ['post', 'records.consent.store', $record->id]]);
    }
}
