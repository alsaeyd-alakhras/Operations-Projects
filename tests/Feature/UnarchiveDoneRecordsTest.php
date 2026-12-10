<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class UnarchiveDoneRecordsTest extends TestCase
{
    use DatabaseTransactions;

    public function test_only_archived_done_records_leave_the_archive(): void
    {
        $this->be($this->makeSuperAdmin());
        $cases = [];
        foreach ([[1, 1], [1, 0], [0, 1], [0, 0]] as [$archived, $done]) {
            $record = $this->makeRecord(['done' => $done]);
            DB::table('records')->where('id', $record->id)->update(['archived' => $archived, 'updated_at' => '2020-01-01 00:00:00']);
            $cases[] = [$record->id, $archived && $done ? 0 : $archived, $done];
        }

        (require database_path('migrations/2026_12_10_000000_unarchive_done_records.php'))->up();

        foreach ($cases as [$id, $archived, $done]) {
            $this->assertDatabaseHas('records', ['id' => $id, 'archived' => $archived, 'done' => $done, 'updated_at' => '2020-01-01 00:00:00']);
        }
    }
}
