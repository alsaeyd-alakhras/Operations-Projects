<?php

namespace Tests\Feature;

use App\Http\Controllers\RecordFormController;
use App\Models\ColumnProfile;
use App\Models\Record;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class RecordRequiredColumnsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_a_user_whose_profile_hides_required_fields_cannot_add_an_incomplete_record(): void
    {
        $profile = ColumnProfile::create(['name' => 'مقيد بدون فرع', 'columns' => ['phone_number1'], 'restricted' => true]);
        $user = $this->makeUser(['records.create'], ['column_profile_id' => $profile->id]);
        $before = Record::count();

        $response = $this->actingAs($user)->postJson(route('records.store'), ['name' => 'مريض', 'phone_number1' => '0590000000']);

        $response->assertStatus(422)->assertJsonValidationErrors('name');
        $this->assertStringStartsWith(RecordFormController::REASON_HIDDEN_REQUIRED, $response->json('errors.name.0'));
        $this->assertStringContainsString('الفرع', $response->json('errors.name.0'));
        $this->assertSame($before, Record::count());
    }
}
