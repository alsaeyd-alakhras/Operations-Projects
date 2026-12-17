<?php

namespace App\Console\Commands;

use App\Models\Logs;
use App\Models\Record;
use App\Support\ClosureReasonFromNotes;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/** سبب الإغلاق للحالات المغلقة القديمة من ملاحظاتها. معاينة ما لم يُمرر --apply. */
class SuggestClosureReasonsCommand extends Command
{
    protected $signature = 'records:suggest-closure-reasons {--apply : اكتب الأسباب المقترحة}';

    protected $description = 'اقتراح سبب الإغلاق للحالات المغلقة بلا سبب';

    public function handle(): int
    {
        $found = [];
        $unknown = 0;
        Record::query()
            ->where('archived', 1)->where('done', 0)->whereNull('closure_reason')
            ->orderBy('id')
            ->get(['id', 'name', 'notes', 'notes_2'])
            ->each(function (Record $record) use (&$found, &$unknown) {
                $notes = trim($record->notes.' | '.$record->notes_2, ' |');
                $reason = ClosureReasonFromNotes::suggest($notes);
                if ($reason === null) {
                    $unknown++;

                    return;
                }
                $found[$reason][] = [$record->id, $record->name, Record::CLOSURE_REASONS[$reason], $notes];
            });

        $rows = $found ? array_merge(...array_values($found)) : [];
        $this->table(['السبب المقترح', 'العدد'], array_map(fn (string $reason) => [Record::CLOSURE_REASONS[$reason], count($found[$reason])], array_keys($found)));
        $this->info('مقترح: '.count($rows).'، يبقى بلا سبب: '.$unknown);
        if ($rows === []) {
            return self::SUCCESS;
        }

        $file = 'reports/closure-reasons-'.now()->format('Ymd-His').'.csv';
        $handle = fopen('php://temp', 'r+');
        fwrite($handle, "\xEF\xBB\xBF");
        foreach ([['رقم السجل', 'الاسم', 'السبب المقترح', 'الملاحظات'], ...$rows] as $row) {
            // نص المستخدم لا يُفتح في Excel كمعادلة
            fputcsv($handle, array_map(fn ($value) => preg_match('/\A[=+\-@]/', (string) $value) ? "'".$value : $value, $row), ',', '"', '');
        }
        rewind($handle);
        Storage::disk('local')->put($file, stream_get_contents($handle));
        fclose($handle);
        $this->info('التفاصيل: '.Storage::disk('local')->path($file));

        if (! $this->option('apply')) {
            $this->warn('معاينة فقط، لم يُكتب شيء. أعد الأمر مع --apply للكتابة.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($found, $rows) {
            foreach ($found as $reason => $items) {
                DB::table('records')->whereIn('id', array_column($items, 0))->whereNull('closure_reason')->update(['closure_reason' => $reason]);
            }
            Logs::create(['type' => 'update', 'message' => 'تعبئة سبب الإغلاق من الملاحظات لـ'.count($rows).' حالة', 'user_id' => null, 'user_name' => 'النظام']);
        });
        $this->info('كُتبت الأسباب.');

        return self::SUCCESS;
    }
}
