<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\TestCase;

/** المالك: B. */
class FormStubsTest extends TestCase
{
    use AssertsStubRoutes, DatabaseTransactions;

    public function test_form_lookups_are_not_built_yet(): void
    {
        $this->assertStubRoutes([
            ['get', 'records.checkDuplicate'], ['get', 'records.doctorOptions'], ['get', 'records.organisations.index'],
            ['post', 'records.organisations.store'], ['get', 'records.organisations.checkNumber'],
        ]);
    }
}
