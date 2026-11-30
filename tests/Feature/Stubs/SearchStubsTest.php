<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\TestCase;

/** المالك: G. */
class SearchStubsTest extends TestCase
{
    use AssertsStubRoutes, DatabaseTransactions;

    public function test_cross_page_search_is_not_built_yet(): void
    {
        $this->assertStubRoutes([['get', 'records.search']]);
        $this->assertNotLinked(['records.search']);
    }
}
