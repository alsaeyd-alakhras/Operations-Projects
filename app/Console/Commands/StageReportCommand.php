<?php

namespace App\Console\Commands;

use App\Models\Record;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** تقرير للقراءة فقط: عدد السجلات في كل صفحة (خطة 1.1 والموجة 4). */
class StageReportCommand extends Command
{
    protected $signature = 'records:stage-report';

    protected $description = 'عدد سجلات يافا في كل صفحة من الصفحات الخمس (قراءة فقط)';

    public function handle(): int
    {
        $total = Record::withoutGlobalScopes()->count();
        $counts = Record::stageCounts(Record::withoutGlobalScopes());

        $this->line('database: '.DB::connection()->getDatabaseName());
        $this->table(['stage', 'الصفحة', 'count'], collect(Record::STAGES)
            ->map(fn (string $label, string $stage) => [$stage, $label, $counts[$stage]])
            ->values()->all());
        $this->line('total: '.$total);

        if (Schema::hasColumn('records', 'nomination_source')) {
            $legacy = Record::withoutGlobalScopes()->where(fn ($query) => $query->whereNull('nomination_source')->orWhere('nomination_source', ''))->count();
            $this->line('legacy (nomination_source empty): '.$legacy);
        }

        if (array_sum($counts) !== $total) {
            $this->error('مجموع الصفحات لا يساوي عدد السجلات');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
