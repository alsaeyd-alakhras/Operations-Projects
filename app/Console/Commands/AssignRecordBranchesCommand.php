<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Support\ArabicText;
use App\Support\BranchFromAddress;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * يوزّع حالات سنة محددة التي لم تُنفذ (صفحتا «جديد» و«الترشيح») على الفروع حسب العنوان الحالي.
 * لا يغيّر فرعاً محدداً مسبقاً، ولا يكتب إلا branch_id. بدون --apply لا يحفظ شيئاً.
 */
class AssignRecordBranchesCommand extends Command
{
    protected $signature = 'records:assign-branches
        {--year=2026 : سنة الحالات}
        {--apply : حفظ التوزيع (بدونه معاينة فقط)}
        {--empty-to= : اسم فرع تأخذه الحالات ذات العنوان الفارغ}';

    protected $description = 'توزيع الحالات غير المنفذة على الفروع حسب العنوان الحالي';

    public function handle(): int
    {
        $branches = Branch::pluck('id', 'name');
        $fallback = (string) $this->option('empty-to');
        if ($fallback !== '' && ! $branches->has($fallback)) {
            $this->error('لا يوجد فرع باسم «'.$fallback.'». الفروع: '.$branches->keys()->implode('، '));

            return self::FAILURE;
        }
        $year = (int) $this->option('year');

        $records = Record::withoutGlobalScopes()
            ->whereYear('date', $year)
            ->whereNull('branch_id')
            ->where('archived', 0)
            ->where('done', 0)
            ->whereRaw(Record::stageSql()." IN ('new', 'nomination')")
            ->orderBy('id')
            ->get(['id', 'date', 'name', 'patient_ID', 'phone_number1', 'address']);

        $known = $this->addressesByPatient($records->pluck('patient_ID')->all());
        $rows = $records->map(function (Record $record) use ($branches, $known, $fallback) {
            $branch = BranchFromAddress::resolve($record->address);
            $source = 'العنوان';
            if ($branch === null && blank(trim((string) $record->address))) {
                $branch = $known[$record->patient_ID] ?? null;
                $source = 'سجل آخر لنفس الهوية';
                if ($branch === null && $fallback !== '') {
                    $branch = $fallback;
                    $source = 'العنوان فارغ';
                }
            }
            $id = $branch === null ? null : ($branches[$branch] ?? null);

            return [
                'id' => $record->id, 'date' => $record->date, 'name' => $record->name,
                'patient_ID' => $record->patient_ID, 'phone' => $record->phone_number1, 'address' => $record->address,
                'branch_id' => $id, 'branch' => $id ? $branch : null, 'source' => $id ? $source : null,
            ];
        });
        [$matched, $unmatched] = $rows->partition(fn (array $row) => $row['branch_id'] !== null);

        $this->info('حالات '.$year.' غير المنفذة بلا فرع: '.$rows->count());
        $this->table(['الفرع', 'العدد'], $matched->countBy('branch')->sortDesc()->map(fn ($count, $name) => [$name, $count])->values()->all());
        $this->line('ستتوزع: '.$matched->count().' — بدون فرع (مراجعة يدوية): '.$unmatched->count());

        $stamp = now()->format('Ymd-His');
        $this->writeCsv("reports/branches-{$stamp}-assigned.csv", $matched);
        $this->writeCsv("reports/branches-{$stamp}-unmatched.csv", $unmatched);

        if (! $this->option('apply')) {
            $this->warn('معاينة فقط. للحفظ أضف --apply');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($matched, $year) {
            foreach ($matched->groupBy('branch_id') as $branchId => $group) {
                // الشرط يتكرر حتى لا يُستبدل فرع حُدد بعد القراءة
                DB::table('records')->whereIn('id', $group->pluck('id'))->whereNull('branch_id')
                    ->update(['branch_id' => $branchId, 'updated_at' => now()]);
            }
            $admin = User::where('super_admin', 1)->orderBy('id')->first();
            if ($admin && $matched->isNotEmpty()) {
                Logs::create([
                    'type' => 'update',
                    'message' => 'توزيع '.$matched->count().' حالة من سنة '.$year.' على الفروع حسب العنوان',
                    'user_id' => $admin->id,
                    'user_name' => $admin->name,
                ]);
            }
        });
        $this->info('تم الحفظ.');

        return self::SUCCESS;
    }

    /**
     * فرع كل مريض حسب عناوين سجلاته الأخرى، فقط إذا دلّت كلها على فرع واحد.
     *
     * @return array<string, string>
     */
    private function addressesByPatient(array $ids): array
    {
        // الأرقام الوهمية (0، فارغ...) تتكرر بين مرضى مختلفين
        $ids = array_filter($ids, fn ($id) => preg_match('/\A[1-9]\d{8}\z/', (string) $id) === 1);
        $found = [];
        foreach (DB::table('records')->whereIn('patient_ID', $ids)->get(['patient_ID', 'address']) as $row) {
            if ($branch = BranchFromAddress::resolve($row->address)) {
                $found[$row->patient_ID][$branch] = true;
            }
        }

        return array_map(fn (array $branches) => array_key_first($branches), array_filter($found, fn (array $branches) => count($branches) === 1));
    }

    private function writeCsv(string $path, $rows): void
    {
        $handle = fopen('php://temp', 'r+');
        fputcsv($handle, ['رقم السجل', 'التاريخ', 'الاسم', 'الهوية', 'الجوال', 'العنوان الحالي', 'الفرع', 'المصدر'], escape: '');
        foreach ($rows as $row) {
            $values = [$row['id'], $row['date'], $row['name'], $row['patient_ID'], $row['phone'], $row['address'], $row['branch'], $row['source']];
            // نص المستخدم لا يتحول إلى معادلة في Excel
            fputcsv($handle, array_map(fn ($value) => preg_match('/\A[=+\-@]/', (string) $value) ? "'".$value : $value, $values), escape: '');
        }
        rewind($handle);
        // BOM حتى يقرأ Excel العربية
        Storage::disk('local')->put($path, "\xEF\xBB\xBF".stream_get_contents($handle));
        fclose($handle);
        $this->line('ملف: '.Storage::disk('local')->path($path));
    }
}
