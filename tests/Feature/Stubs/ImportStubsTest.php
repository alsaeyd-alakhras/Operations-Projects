<?php

namespace Tests\Feature\Stubs;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\TestCase;

/** المالك: F. */
class ImportStubsTest extends TestCase
{
    use AssertsStubRoutes, DatabaseTransactions;

    public function test_the_new_import_is_not_built_yet(): void
    {
        $this->assertStubRoutes([
            ['get', 'records.import.page'], ['get', 'records.import.template'],
            ['post', 'records.import.preview'], ['post', 'records.import.confirm'],
        ]);
        $this->assertNotLinked(['records.import.page']);
    }

    public function test_the_current_import_modal_is_still_on_the_new_page_only(): void
    {
        $this->actingAs($this->makeSuperAdmin());

        $index = $this->get(route('records.index'))->assertOk()->getContent();
        $this->assertStringContainsString('id="importExcel"', $index);
        $this->assertStringContainsString('js/records/import.js', $index);
        $this->assertStringNotContainsString('id="importExcel"', $this->get(route('records.archived'))->assertOk()->getContent());
    }
}
