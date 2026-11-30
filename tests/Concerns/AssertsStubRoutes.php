<?php

namespace Tests\Concerns;

/**
 * مسارات ميزة لم تُنفذ بعد: ترجع 501 ولا رابط لها في صفحة السجلات.
 * صاحب الميزة يحذف ملف اختباره من tests/Feature/Stubs عند تنفيذها.
 */
trait AssertsStubRoutes
{
    /** @param  array<int, array{0: string, 1: string, 2?: mixed}>  $routes  [method, route, parameters] */
    protected function assertStubRoutes(array $routes): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach ($routes as $route) {
            [$method, $name] = $route;
            $this->{$method}(route($name, $route[2] ?? []))->assertStatus(501);
        }
    }

    /** لا href لهذه الروابط في صفحتي السجلات. */
    protected function assertNotLinked(array $names): void
    {
        $this->actingAs($this->makeSuperAdmin());

        foreach (['records.index', 'records.archived'] as $page) {
            $html = $this->get(route($page))->assertOk()->getContent();
            foreach ($names as $name) {
                $this->assertStringNotContainsString('href="'.route($name).'"', $html, $name);
            }
        }
    }
}
