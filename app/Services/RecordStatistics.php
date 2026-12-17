<?php

namespace App\Services;

use App\Models\Branch;
use App\Models\ColumnProfile;
use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Record;
use App\Models\User;
use App\Support\ArabicText;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * إحصائيات يافا (خطة 2.4). قراءة فقط، والتجميع كله في SQL.
 * المراحل من Record::stageCounts/stageSql فتطابق صفحاتها، وكل توزيع يخص عموداً محجوباً عن المستخدم لا يُحسب.
 * الأرشيف يدخل في الأرقام لمن يملك records.archive فقط.
 */
class RecordStatistics
{
    /** أقصى عدد صفوف في قوائم الطبيب والعملية والمؤسسة؛ الباقي يُجمع في «other». */
    public const MAX_ROWS = 100;

    public const MONEY_FIELDS = ['amount', 'doctor_share', 'anesthesiologists_share', 'bed', 'private'];

    /** مفتاح السجلات القديمة (جهة ترشيحها فارغة) في توزيع جهة الترشيح. */
    public const LEGACY_SOURCE = 'legacy';

    public const UNSPECIFIED = 'غير محدد';

    /** أطول مدى شهري تُملأ فراغاته (تاريخ مكتوب خطأ لا يولد آلاف الأشهر). */
    private const MAX_FILLED_MONTHS = 120;

    /** @param  Closure(string): bool  $columnAllowed  قيد أعمدة المستخدم (RecordColumnAccess::columnAllowed) */
    public function __construct(private User $user, private Closure $columnAllowed)
    {
    }

    public function includesArchive(): bool
    {
        return $this->user->can('archive', Record::class);
    }

    /**
     * ما يحق للمستخدم رؤيته من أقسام وفلاتر.
     *
     * @return array<string, bool>
     */
    public function sections(): array
    {
        return [
            'waiting_office' => $this->allowed('eligible_label'),
            'waiting_management' => $this->allowed('management_status'),
            'monthly' => $this->allowed('date'),
            'period' => $this->allowed('date'),
            'new_only' => $this->allowed('nomination_source'),
            'branches' => $this->allowed('branch_name'),
            'sources' => $this->allowed('nomination_source'),
            'organisations' => $this->allowed('nomination_source') && $this->allowed('financier'),
            'doctors' => $this->allowed('doctor'),
            'operations' => $this->allowed('operation'),
            'consent' => Record::userCanViewConsent($this->user),
            'money' => $this->moneyFields() !== [],
        ];
    }

    /** سنوات السجلات الظاهرة للمستخدم، الأحدث أولاً. */
    public function years(): array
    {
        return $this->query([])
            ->whereNotNull('records.date')
            ->toBase()
            ->selectRaw('DISTINCT YEAR(records.date) as year')
            ->orderByDesc('year')
            ->pluck('year')
            ->map(fn ($year) => (int) $year)
            ->all();
    }

    /**
     * @param  array{year?: ?int, from_date?: ?string, to_date?: ?string, new_only?: bool}  $filters
     */
    public function build(array $filters = []): array
    {
        $filters = $this->normaliseFilters($filters);
        $sections = $this->sections();
        $stages = Record::stageCounts($this->query($filters));
        if (! $this->includesArchive()) {
            unset($stages[Record::STAGE_ARCHIVED]);
        }

        return [
            'filters' => $filters,
            'includes_archive' => $this->includesArchive(),
            'total' => array_sum($stages),
            'stages' => $stages,
            'pending' => $this->pending($filters, $sections),
            'monthly' => $sections['monthly'] ? $this->monthly($filters) : null,
            'branches' => $sections['branches'] ? $this->branches($filters) : null,
            'sources' => $sections['sources'] ? $this->sources($filters) : null,
            'organisations' => $sections['organisations'] ? $this->organisations($filters) : null,
            'doctors' => $sections['doctors'] ? $this->doctors($filters) : null,
            'operations' => $sections['operations'] ? $this->operations($filters) : null,
            'consent' => $sections['consent'] ? $this->consent($filters) : null,
            'money' => $sections['money'] ? $this->money($filters) : null,
        ];
    }

    /** الفلتر على عمود محجوب يُتجاهل، كما في صفحات السجلات. */
    private function normaliseFilters(array $filters): array
    {
        $date = $this->allowed('date');

        return [
            'year' => empty($filters['year']) ? null : (int) $filters['year'],
            'from_date' => $date ? ($filters['from_date'] ?? null) : null,
            'to_date' => $date ? ($filters['to_date'] ?? null) : null,
            'new_only' => $this->allowed('nomination_source') && ! empty($filters['new_only']),
        ];
    }

    /** نطاق كل الأرقام. السنة والفترة بنفس شروط صفحات السجلات. */
    private function query(array $filters): Builder
    {
        $query = Record::query();
        if (! $this->includesArchive()) {
            $query->where('records.archived', 0);
        }
        if (! empty($filters['year'])) {
            $query->whereYear('records.date', $filters['year']);
        }
        if (! empty($filters['from_date'])) {
            $query->whereDate('records.date', '>=', $filters['from_date']);
        }
        if (! empty($filters['to_date'])) {
            $query->whereDate('records.date', '<=', $filters['to_date']);
        }
        // «الجديد فقط»: ما ليس سجلاً قديماً (انظر Record::isLegacy)
        if (! empty($filters['new_only'])) {
            $query->whereNotNull('records.nomination_source')->where('records.nomination_source', '<>', '');
        }

        return $query;
    }

    /** استعلام تجميع: بلا أعمدة ولا ترتيب، مع بقاء قيود الموديل. */
    private function aggregate(array $filters): QueryBuilder
    {
        return $this->query($filters)->toBase();
    }

    /**
     * أين تقف الحالات المفتوحة. «جديد» = بانتظار المكتب + بلا فرع، و«الترشيح» = بانتظار الإدارة + بانتظار التنفيذ.
     */
    private function pending(array $filters, array $sections): array
    {
        $stage = fn (string $stage) => $this->query($filters)->stage($stage);
        $pending = [];

        if ($sections['waiting_office']) {
            $pending['office'] = $stage(Record::STAGE_NEW)->whereNotNull('records.branch_id')->count();
        }
        if ($sections['waiting_management']) {
            $pending['management'] = $stage(Record::STAGE_NOMINATION)
                ->where(fn (Builder $q) => $q->whereNull('records.management_status')->orWhere('records.management_status', '<>', 'approved'))
                ->count();
            $pending['approved'] = $stage(Record::STAGE_NOMINATION)->where('records.management_status', 'approved')->count();
        }
        if ($sections['branches']) {
            $pending['no_branch'] = $stage(Record::STAGE_NEW)->whereNull('records.branch_id')->count();
        }

        return $pending;
    }

    /** حسب شهر تاريخ السجل؛ done فارغ لمن لا يرى عمود «تمت». */
    private function monthly(array $filters): array
    {
        $month = "DATE_FORMAT(records.date, '%Y-%m')";
        $rows = $this->aggregate($filters)
            ->whereNotNull('records.date')
            ->selectRaw("{$month} as month, COUNT(*) as total, SUM(CASE WHEN records.done = 1 THEN 1 ELSE 0 END) as done_count")
            ->groupByRaw($month)
            ->orderByRaw($month)
            ->get()
            ->keyBy('month');

        if ($rows->isEmpty()) {
            return [];
        }

        $months = $rows->keys()->all();
        $first = CarbonImmutable::createFromFormat('!Y-m', $months[0]);
        $last = CarbonImmutable::createFromFormat('!Y-m', $months[count($months) - 1]);
        if ($first->diffInMonths($last) < self::MAX_FILLED_MONTHS) {
            $months = [];
            for ($cursor = $first; $cursor <= $last; $cursor = $cursor->addMonth()) {
                $months[] = $cursor->format('Y-m');
            }
        }

        $showDone = $this->allowed('done');

        return array_map(fn (string $key) => [
            'month' => $key,
            'total' => (int) ($rows[$key]->total ?? 0),
            'done' => $showDone ? (int) ($rows[$key]->done_count ?? 0) : null,
        ], $months);
    }

    /** كل الفروع (ولو بلا حالات) مرتبة بالإجمالي، و«بلا فرع» في الآخر. */
    private function branches(array $filters): array
    {
        $sql = Record::stageSql();
        $rows = $this->aggregate($filters)
            ->selectRaw("records.branch_id as branch_id, {$sql} as record_stage, COUNT(*) as aggregate")
            ->groupByRaw('records.branch_id, record_stage')
            ->get();

        $stages = array_keys(Record::STAGES);
        if (! $this->includesArchive()) {
            $stages = array_values(array_diff($stages, [Record::STAGE_ARCHIVED]));
        }
        $empty = fn (?int $id, string $label) => ['id' => $id, 'label' => $label, 'counts' => array_fill_keys($stages, 0), 'total' => 0];

        $branches = [];
        foreach (Branch::orderBy('name')->pluck('name', 'id') as $id => $name) {
            $branches[$id] = $empty((int) $id, $name);
        }
        $none = $empty(null, 'بلا فرع');

        foreach ($rows as $row) {
            if ($row->branch_id === null) {
                $none['counts'][$row->record_stage] += (int) $row->aggregate;
                $none['total'] += (int) $row->aggregate;

                continue;
            }
            $id = (int) $row->branch_id;
            $branches[$id] ??= $empty($id, 'فرع محذوف رقم '.$id);
            $branches[$id]['counts'][$row->record_stage] += (int) $row->aggregate;
            $branches[$id]['total'] += (int) $row->aggregate;
        }

        $branches = collect($branches)->sortByDesc('total')->values()->all();
        if ($none['total'] > 0) {
            $branches[] = $none;
        }

        return $branches;
    }

    private function sources(array $filters): array
    {
        $rows = $this->aggregate($filters)
            ->selectRaw('records.nomination_source as source, COUNT(*) as aggregate')
            ->groupBy('records.nomination_source')
            ->get();

        $counts = array_fill_keys(array_keys(Record::NOMINATION_SOURCES), 0);
        foreach ($rows as $row) {
            $key = blank($row->source) ? self::LEGACY_SOURCE : $row->source;
            $counts[$key] = ($counts[$key] ?? 0) + (int) $row->aggregate;
        }
        $labels = Record::NOMINATION_SOURCES + [self::LEGACY_SOURCE => 'سجلات قديمة بلا جهة'];

        return collect($counts)
            ->map(fn (int $count, string $key) => ['key' => $key, 'label' => $labels[$key] ?? $key, 'count' => $count])
            ->values()
            ->all();
    }

    /** المؤسسة هي الممول: حالات جهتها «مؤسسة» حسب رقم الممول. */
    private function organisations(array $filters): array
    {
        $rows = $this->aggregate($filters)
            ->where('records.nomination_source', Record::SOURCE_INSTITUTION)
            ->selectRaw('records.financier_number as number, COUNT(*) as aggregate')
            ->groupBy('records.financier_number')
            ->get();

        $names = Financier::whereIn('financier_number', $rows->pluck('number')->filter()->all())
            ->orderByDesc('id')
            ->pluck('name', 'financier_number');
        $showNumber = $this->allowed('financier_number');

        return $this->ranked($rows->map(function ($row) use ($names, $showNumber) {
            $number = (string) $row->number;
            $label = match (true) {
                $number === '' => 'بلا رقم ممول',
                isset($names[$number]) => $names[$number],
                $showNumber => 'رقم '.$number.' (غير موجود في الممولين)',
                default => 'ممول غير معرّف',
            };
            // من لا يرى رقم الممول لا يميز بين رقمين غير معرفين
            $key = isset($names[$number]) || $showNumber ? 'n:'.$number : 'unknown';

            return ['key' => $key, 'label' => $label, 'count' => (int) $row->aggregate];
        }));
    }

    /** الصيغ المدمجة وفروق «أ/ا» و«د» تُجمع عند العرض؛ السجلات لا تتغير. */
    private function doctors(array $filters): array
    {
        $lookup = Doctor::lookup();

        return $this->textBreakdown($filters, 'doctor', function (string $raw) use ($lookup) {
            $key = Doctor::normalize($raw);
            if ($key === '') {
                return null;
            }
            if (isset($lookup[$key])) {
                return ['d:'.$lookup[$key]['id'], $lookup[$key]['name'], true];
            }

            return ['t:'.$key, Doctor::cleanName($raw), false];
        });
    }

    private function operations(array $filters): array
    {
        return $this->textBreakdown($filters, 'operation', function (string $raw) {
            $key = mb_strtolower(ArabicText::normalize($raw));

            return $key === '' ? null : ['t:'.$key, ArabicText::squish($raw), false];
        });
    }

    /**
     * تجميع عمود نصي حر.
     *
     * @param  Closure(string): ?array{0: string, 1: string, 2: bool}  $resolve  [مفتاح الدمج، التسمية، تسمية معتمدة؟] أو null للفارغ
     */
    private function textBreakdown(array $filters, string $column, Closure $resolve): array
    {
        $rows = $this->aggregate($filters)
            ->selectRaw("records.{$column} as value, COUNT(*) as aggregate")
            ->groupBy('records.'.$column)
            ->get();

        $groups = [];
        $blank = 0;
        foreach ($rows as $row) {
            $count = (int) $row->aggregate;
            $match = $resolve((string) $row->value);
            if ($match === null) {
                $blank += $count;

                continue;
            }
            [$key, $label, $canonical] = $match;
            $group = $groups[$key] ?? ['key' => $key, 'label' => $label, 'count' => 0, 'best' => 0];
            // بلا اسم معتمد: تُعرض الصيغة الأكثر استعمالاً
            if (! $canonical && ($count > $group['best'] || ($count === $group['best'] && strcmp($label, $group['label']) < 0))) {
                $group['label'] = $label;
                $group['best'] = $count;
            }
            $group['count'] += $count;
            $groups[$key] = $group;
        }

        return $this->ranked(collect(array_values($groups)), $blank);
    }

    /**
     * ترتيب تنازلي مع قص الذيل. total = مجموع الصفوف + other + blank.
     *
     * @return array{rows: array<int, array{label: string, count: int}>, groups: int, other: int, blank: int, total: int}
     */
    private function ranked(\Illuminate\Support\Collection $groups, int $blank = 0): array
    {
        // دمج المفاتيح المتطابقة (مثل «ممول غير معرّف»)
        $merged = $groups->groupBy('key')->map(fn ($same) => ['label' => $same->first()['label'], 'count' => $same->sum('count')])
            ->values()
            ->sort(fn (array $a, array $b) => [$b['count'], $a['label']] <=> [$a['count'], $b['label']])
            ->values();

        return [
            'rows' => $merged->take(self::MAX_ROWS)->all(),
            'groups' => $merged->count(),
            'other' => (int) $merged->slice(self::MAX_ROWS)->sum('count'),
            'blank' => $blank,
            'total' => (int) $merged->sum('count') + $blank,
        ];
    }

    /** مرفوع / لم يُرفع لكل الحالات، وللمنفذة منها لمن يرى عمود «تمت». */
    private function consent(array $filters): array
    {
        $has = "records.consent_path IS NOT NULL AND records.consent_path <> ''";
        $row = $this->aggregate($filters)
            ->selectRaw("COUNT(*) as total, SUM(CASE WHEN {$has} THEN 1 ELSE 0 END) as uploaded,"
                .' SUM(CASE WHEN records.done = 1 THEN 1 ELSE 0 END) as done_total,'
                ." SUM(CASE WHEN records.done = 1 AND {$has} THEN 1 ELSE 0 END) as done_uploaded")
            ->first();

        $split = fn ($total, $uploaded) => ['total' => (int) $total, 'uploaded' => (int) $uploaded, 'missing' => (int) $total - (int) $uploaded];

        return [
            'all' => $split($row->total, $row->uploaded),
            'done' => $this->allowed('done') ? $split($row->done_total, $row->done_uploaded) : null,
        ];
    }

    /** مجاميع الأعمدة المالية لكل صفحة، لأصحاب الصلاحية المالية فقط. */
    private function money(array $filters): array
    {
        $fields = $this->moneyFields();
        $sql = Record::stageSql();
        $sums = implode(', ', array_map(fn (string $field) => "COALESCE(SUM(records.{$field}), 0) as {$field}", $fields));
        $rows = $this->aggregate($filters)
            ->selectRaw("{$sql} as record_stage, {$sums}")
            ->groupByRaw('record_stage')
            ->get()
            ->keyBy('record_stage');

        $totals = array_fill_keys($fields, 0);
        $stages = [];
        foreach (Record::STAGES as $stage => $label) {
            if ($stage === Record::STAGE_ARCHIVED && ! $this->includesArchive()) {
                continue;
            }
            $values = [];
            foreach ($fields as $field) {
                $values[$field] = (int) ($rows[$stage]->{$field} ?? 0);
                $totals[$field] += $values[$field];
            }
            $stages[] = ['key' => $stage, 'label' => $label, 'values' => $values];
        }

        return [
            'fields' => array_map(fn (string $field) => ['key' => $field, 'label' => ColumnProfile::COLUMNS[$field]], $fields),
            'stages' => $stages,
            'totals' => $totals,
        ];
    }

    /** @return array<int, string> */
    private function moneyFields(): array
    {
        if (! $this->user->can('financial', Record::class)) {
            return [];
        }

        return array_values(array_filter(self::MONEY_FIELDS, fn (string $field) => ($field !== 'private' || Record::showsPrivate()) && $this->allowed($field)));
    }

    private function allowed(string $column): bool
    {
        return ($this->columnAllowed)($column);
    }
}
