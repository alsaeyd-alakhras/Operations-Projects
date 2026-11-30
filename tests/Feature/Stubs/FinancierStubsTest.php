<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\TestCase;

/** المالك: H. */
class FinancierStubsTest extends TestCase
{
    use AssertsStubRoutes, DatabaseTransactions;

    public function test_new_financier_features_are_not_built_yet(): void
    {
        $this->assertStubRoutes([
            ['get', 'financiers.filterOptions'], ['post', 'financiers.export'], ['get', 'financiers.orphans'],
            ['post', 'financiers.orphans.store'], ['get', 'financiers.checkNumber'],
        ]);
    }
}
