<?php

namespace Tests\Feature;

use App\Support\ClosureReasonFromNotes;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ClosureReasonSuggestTest extends TestCase
{
    use DatabaseTransactions;

    public function test_reasons_are_read_from_notes(): void
    {
        foreach ([
            'وفاة المريضة' => 'death', 'متوفية' => 'death', 'استشهد' => 'martyr',
            'تم عمل العملية في يافا' => 'done_outside', 'لا يحتاج عملية' => 'not_needed',
            'لاغي رفض العملية' => 'declined', 'لم يرد ع الجوال' => 'unreachable',
            'لم يتم عمل العملية وهوة بحاجة' => null, 'المرحلة الثانية' => null, '' => null,
        ] as $notes => $expected) {
            $this->assertSame($expected, ClosureReasonFromNotes::suggest($notes), $notes);
        }
    }

    public function test_the_command_writes_only_with_apply_and_keeps_chosen_reasons(): void
    {
        Storage::fake('local');
        $old = $this->makeRecord(['archived' => 1, 'notes' => 'متوفي']);
        $chosen = $this->makeRecord(['archived' => 1, 'notes' => 'متوفي', 'closure_reason' => null]);
        $chosen->newQuery()->whereKey($chosen->id)->update(['closure_reason' => 'martyr']);
        $open = $this->makeRecord(['notes' => 'متوفي']);

        $this->artisan('records:suggest-closure-reasons')->assertSuccessful();
        $this->assertNull($this->freshRecord($old)->closure_reason);

        $this->artisan('records:suggest-closure-reasons', ['--apply' => true])->assertSuccessful();
        $this->assertSame('death', $this->freshRecord($old)->closure_reason);
        $this->assertSame('martyr', $this->freshRecord($chosen)->closure_reason);
        $this->assertNull($this->freshRecord($open)->closure_reason);
    }
}
