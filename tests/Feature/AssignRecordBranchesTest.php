<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Support\BranchFromAddress;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AssignRecordBranchesTest extends TestCase
{
    use DatabaseTransactions;

    public function test_the_branch_comes_from_the_current_address(): void
    {
        foreach ([
            'دير البلح' => 'دير البلح', 'ديرالبلح -المزرعة' => 'دير البلح', 'دير البلحض' => 'دير البلح', 'دي' => 'دير البلح',
            'دير البلح-نازح من رفح' => 'دير البلح', 'رفح -نازح دير البلح' => 'دير البلح', 'النصيرات-نازح' => 'النصيرات',
            'بيت لاهيا نازح-زوايدة' => 'الزوايدة', 'غزة -نازح مواصي' => 'خانيونس', 'النصيرات -السوارحة' => 'النصيرات',
            'المغازي -مسجد احمد ياسين' => 'المغازي', 'الشمال' => 'جباليا', 'غزة- الرمال' => 'غزة', 'القرارة' => 'خانيونس',
        ] as $address => $branch) {
            $this->assertSame($branch, BranchFromAddress::resolve($address), $address);
        }
        $this->assertNull(BranchFromAddress::resolve('الزهراء'));
        $this->assertNull(BranchFromAddress::resolve('  '));
    }

    public function test_it_previews_then_assigns_only_open_records_without_a_branch(): void
    {
        Storage::fake('local');
        $deir = Branch::firstOrCreate(['name' => 'دير البلح'])->id;
        $gaza = Branch::firstOrCreate(['name' => 'غزة'])->id;
        $open = $this->makeRecord(['date' => '2026-03-01', 'address' => 'دير البلح', 'branch_id' => null, 'done' => 0]);
        $done = $this->makeRecord(['date' => '2026-03-01', 'address' => 'دير البلح', 'branch_id' => null, 'done' => 1]);
        $old = $this->makeRecord(['date' => '2025-03-01', 'address' => 'دير البلح', 'branch_id' => null, 'done' => 0]);
        $set = $this->makeRecord(['date' => '2026-03-01', 'address' => 'دير البلح', 'branch_id' => $gaza, 'done' => 0]);
        $empty = $this->makeRecord(['date' => '2026-03-01', 'address' => null, 'patient_ID' => '', 'branch_id' => null, 'done' => 0]);
        $branchOf = fn ($record) => DB::table('records')->where('id', $record->id)->value('branch_id');

        $this->artisan('records:assign-branches')->assertSuccessful();
        $this->assertNull($branchOf($open));

        $this->artisan('records:assign-branches', ['--apply' => true])->assertSuccessful();
        $this->assertEquals($deir, $branchOf($open));
        $this->assertNull($branchOf($done));
        $this->assertNull($branchOf($old));
        $this->assertEquals($gaza, $branchOf($set));
        $this->assertNull($branchOf($empty));

        $this->artisan('records:assign-branches', ['--apply' => true, '--empty-to' => 'غزة'])->assertSuccessful();
        $this->assertEquals($gaza, $branchOf($empty));
    }
}
