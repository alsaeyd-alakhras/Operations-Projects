<?php

namespace Tests\Feature\Stubs;

use App\Models\Doctor;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Concerns\AssertsStubRoutes;
use Tests\TestCase;

/** المالك: C. */
class DoctorStubsTest extends TestCase
{
    use AssertsStubRoutes, DatabaseTransactions;

    public function test_doctor_pages_are_not_built_yet(): void
    {
        $doctor = Doctor::findOrCreateByName('طبيب للمسارات');

        $this->assertStubRoutes([
            ['get', 'doctors.index'], ['get', 'doctors.create'], ['post', 'doctors.store'], ['get', 'doctors.edit', $doctor->id],
            ['put', 'doctors.update', $doctor->id], ['delete', 'doctors.destroy', $doctor->id], ['post', 'doctors.merge'],
        ]);
    }
}
