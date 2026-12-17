<?php

namespace Tests\Feature;

use App\Models\Branch;
use App\Models\Record;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** خطة 1.1: توزيع السجلات على الصفحات الخمس. */
class RecordStageTest extends TestCase
{
    use DatabaseTransactions;

    /** [archived, done, management_status, eligible, الصفحة] */
    public static function stageTable(): array
    {
        return [
            'الأرشيف يسبق كل شيء' => [1, 1, 'rejected', false, 'archived'],
            'مؤرشف جديد' => [1, 0, null, null, 'archived'],
            'تمت تسبق رفض الإدارة' => [0, 1, 'rejected', false, 'done'],
            'تمت بلا قرارات' => [0, 1, null, null, 'done'],
            'الإدارة ترفض ما وافق عليه المكتب' => [0, 0, 'rejected', true, 'rejected'],
            'الإدارة ترفض بلا رد' => [0, 0, 'rejected', null, 'rejected'],
            'الإدارة توافق على ما رفضه المكتب' => [0, 0, 'approved', false, 'nomination'],
            'الإدارة توافق بلا رد' => [0, 0, 'approved', null, 'nomination'],
            'المكتب لا يستحق' => [0, 0, null, false, 'rejected'],
            'المكتب لا يستحق والإدارة قيد الانتظار' => [0, 0, 'pending', false, 'rejected'],
            'المكتب يستحق' => [0, 0, null, true, 'nomination'],
            'المكتب يستحق والإدارة قيد الانتظار' => [0, 0, 'pending', true, 'nomination'],
            'لا رد ولا قرار' => [0, 0, null, null, 'new'],
            'لا رد وقيد الانتظار' => [0, 0, 'pending', null, 'new'],
            'حالة إدارة فارغة نصياً' => [0, 0, '', null, 'new'],
        ];
    }

    #[DataProvider('stageTable')]
    public function test_stage_follows_the_plan_table(int $archived, int $done, ?string $management, ?bool $eligible, string $stage): void
    {
        $record = $this->makeRecord(['archived' => $archived, 'done' => $done, 'management_status' => $management, 'eligible' => $eligible]);

        $this->assertSame($stage, $record->stage);
        $this->assertSame(Record::STAGES[$stage], $record->stage_label);
        foreach (array_keys(Record::STAGES) as $candidate) {
            $this->assertSame($candidate === $stage ? 1 : 0, Record::whereKey($record->id)->stage($candidate)->count(), $candidate);
        }
    }

    public function test_sql_and_php_agree_for_every_combination_and_every_record_has_one_page(): void
    {
        $before = Record::stageCounts();
        $expected = $before;
        $ids = [];

        foreach ([0, 1] as $archived) {
            foreach ([0, 1] as $done) {
                foreach ([null, '', 'pending', 'approved', 'rejected'] as $management) {
                    foreach ([null, false, true] as $eligible) {
                        $record = $this->makeRecord(['archived' => $archived, 'done' => $done, 'management_status' => $management, 'eligible' => $eligible]);
                        $ids[$record->stage][] = $record->id;
                        $expected[$record->stage]++;
                    }
                }
            }
        }

        $this->assertSame($expected, Record::stageCounts());
        foreach ($ids as $stage => $stageIds) {
            $this->assertEqualsCanonicalizing($stageIds, Record::query()->stage($stage)->whereKey(array_merge(...array_values($ids)))->pluck('id')->all(), $stage);
        }
        $this->assertSame(Record::count(), array_sum(Record::stageCounts()));
    }

    public function test_counts_respect_the_branch_scope_and_a_filtered_query(): void
    {
        $branch = Branch::create(['name' => 'فرع '.Str::random(8)]);
        $this->makeRecord(['branch_id' => $branch->id, 'eligible' => true, 'date' => '2001-01-01']);
        $this->makeRecord(['branch_id' => $branch->id, 'date' => '2002-01-01']);
        $this->makeRecord(['date' => '2001-01-01']);

        // استعلام فيه join على الممولين (لديهم عمود stage) لا يلتبس
        $query = Record::query()->leftJoin('financiers', 'financiers.financier_number', '=', 'records.financier_number')
            ->select('records.*')->whereYear('records.date', 2001)->orderBy('records.date');
        $counts = Record::stageCounts($query);
        $this->assertSame(1, $counts['nomination']);
        $this->assertSame(1, $counts['new']);
        $this->assertSame(['records.*'], $query->getQuery()->columns, 'الاستعلام الأصلي لا يتغير');

        $this->actingAs($this->makeUser(['records.view'], ['branch_id' => $branch->id]));
        $this->assertSame(['new' => 1, 'nomination' => 1, 'done' => 0, 'completed' => 0, 'rejected' => 0, 'archived' => 0], Record::stageCounts());
    }

    public function test_the_stage_report_command_prints_every_page_and_writes_nothing(): void
    {
        $this->makeRecord(['archived' => 1]);
        $this->makeRecord(['done' => 1, 'nomination_source' => null]);
        $this->makeRecord();
        $latest = Record::max('updated_at');
        $counts = Record::stageCounts();

        $this->assertSame(0, Artisan::call('records:stage-report'));
        $output = Artisan::output();

        foreach (Record::STAGES as $stage => $label) {
            $this->assertMatchesRegularExpression('/\|\s*'.$stage.'\s*\|\s*'.preg_quote($label, '/').'\s*\|\s*'.$counts[$stage].'\s*\|/u', $output);
        }
        $this->assertStringContainsString('total: '.Record::count(), $output);
        $this->assertSame($latest, Record::max('updated_at'));
        $this->assertSame($counts, Record::stageCounts());
    }
}
