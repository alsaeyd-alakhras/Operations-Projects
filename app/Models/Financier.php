<?php

namespace App\Models;

use App\Support\UploadedDocument;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * الممول هو نفسه «المؤسسة» في جهة الترشيح. الربط بالسجلات عبر financier_number (نص) بدون مفتاح خارجي.
 */
class Financier extends Model
{
    use HasFactory;

    /** من طرف الجمعية (مربوط بتخصيص في برنامج التخصيصات) أو خارجي. */
    public const TYPE_ASSOCIATION = 'association';

    public const TYPE_EXTERNAL = 'external';

    public const TYPES = [
        self::TYPE_ASSOCIATION => 'من الجمعية',
        self::TYPE_EXTERNAL => 'خارجي',
    ];

    /** تسلسل الخارجي يبدأ من هنا. */
    public const EXTERNAL_FIRST = 1001;

    /** أرقام ممولي الجمعية (سنة + رقم الموازنة) ثمانية أرقام؛ تسلسل الخارجي يبقى تحت هذا الحد. */
    public const ASSOCIATION_FLOOR = 10000000;

    /** أول رقم ممول يُقترح تلقائياً لممول الجمعية (ترقيم مستقل عن الخارجي، ورقم التخصيص حقل آخر). */
    public const ASSOCIATION_FIRST = 100001;

    public const ATTACHMENT_DIRECTORY = 'financier-files';

    /** سند القبض: يُرفع إلزامياً عند تحديد «دفع المشروع» (قبض المال). */
    public const RECEIPT_DIRECTORY = 'financier-receipts';

    public const REASON_NEEDS_RECEIPT = 'ارفع سند القبض: لا يُحدد «دفع المشروع (قبض المال)» بدونه';

    /** أعلام المشروع (العمود => التسمية) بترتيب عرضها. */
    public const FLAGS = [
        'completion_project' => 'إنتهاء المشروع',
        'push_project' => 'دفع المشروع (قبض المال)',
        'project_distribution' => 'توزيع المشروع',
        'project_archive' => 'أرشفة المشروع',
    ];

    /** العمود archive إلزامي بلا قيمة افتراضية في القاعدة الحقيقية (أُضيف يدوياً). */
    protected $attributes = ['archive' => 0, 'type' => self::TYPE_EXTERNAL];

    protected $fillable = [
        'financier_number',
        'name',
        'stage',
        'maneger_name',
        'amount_ils',
        'number_cases',
        'completion_project',
        'push_project',
        'project_distribution',
        'project_archive',
        'archive',
        'type',
        'allocation_year',
        'allocation_number',
    ];

    /** مسار المرفق لا يخرج للواجهة؛ يُفتح من route يفحص الصلاحية. */
    protected $hidden = ['attachment_path', 'receipt_path'];

    protected $casts = ['receipt_uploaded_at' => 'datetime'];

    /**
     * رقم ممول الجمعية مخزّن «سنة + رقم الموازنة» (مفتاح الربط بالسجلات ولا يتغير)،
     * ويُعرض للمستخدم برقم الموازنة وحده مع السنة بجانبه.
     *
     * @return array{number: string, year: int|null}
     */
    public static function numberParts(int|string|null $number): array
    {
        $number = trim((string) $number);
        if (preg_match('/\A(20\d{2})(\d{4,})\z/', $number, $matches) && (int) $number >= self::ASSOCIATION_FLOOR) {
            return ['number' => (string) (int) $matches[2], 'year' => (int) $matches[1]];
        }

        return ['number' => $number, 'year' => null];
    }

    /** رقم الممول كما يُعرض في النص: «988 (2026)» لممول الجمعية، وغيره كما هو. */
    public static function displayNumber(int|string|null $number): string
    {
        $parts = self::numberParts($number);

        return $parts['year'] === null ? $parts['number'] : $parts['number'].' · '.$parts['year'];
    }

    /**
     * نفس displayNumber بلغة SQL، حتى يطابق الفلتر والبحث ما يراه المستخدم.
     * $column اسم عمود مكتوب في الكود، وليس قادماً من الطلب.
     */
    public static function displayNumberSql(string $column = 'financiers.financier_number'): string
    {
        return "(CASE WHEN {$column} REGEXP '^20[0-9]{6,}$'"
            ." THEN CONCAT(CAST(SUBSTRING({$column}, 5) AS UNSIGNED), ' · ', LEFT({$column}, 4))"
            ." ELSE {$column} END)";
    }

    public function isAssociation(): bool
    {
        return $this->type === self::TYPE_ASSOCIATION;
    }

    public function getTypeLabelAttribute(): string
    {
        return self::TYPES[$this->type] ?? self::TYPES[self::TYPE_EXTERNAL];
    }

    public function notices(): HasMany
    {
        return $this->hasMany(FinancierNotice::class);
    }

    public function hasReceipt(): bool
    {
        return ! blank($this->receipt_path);
    }

    /** اسم من رفع سند القبض (للعرض). */
    public function receiptUploaderName(): ?string
    {
        return $this->receipt_uploaded_by ? User::query()->whereKey($this->receipt_uploaded_by)->value('name') : null;
    }

    public function hasAttachment(): bool
    {
        return ! blank($this->attachment_path);
    }

    protected static function booted(): void
    {
        // القبض يُقرأ من هنا: أي تغيير يمسح ما خُزّن للطلب
        static::saved(fn () => Record::forgetFundedNumbers());
        static::deleted(fn () => Record::forgetFundedNumbers());

        // حذف الممول يحذف مرفقه
        static::deleted(function (Financier $financier) {
            foreach (array_filter([$financier->attachment_path, $financier->receipt_path]) as $path) {
                Storage::disk(UploadedDocument::DISK)->delete($path);
            }
            foreach ($financier->notices()->get() as $notice) {
                Storage::disk(UploadedDocument::DISK)->delete($notice->path);
            }
            $financier->notices()->delete();
        });
    }

    /** رقم ممول الجمعية: السنة ثم رقم الموازنة بأربع خانات (2026 و988 => 20260988). */
    public static function associationNumber(int $year, int $budgetNumber): string
    {
        return $year.str_pad((string) $budgetNumber, 4, '0', STR_PAD_LEFT);
    }

    /** الرقم المقترح للممول الخارجي: أكبر رقم تحت مجال الجمعية في الممولين والسجلات + 1، ولا يقل عن 1001. */
    public static function suggestedNumber(): int
    {
        return self::nextNumber(0, self::ASSOCIATION_FIRST, self::EXTERNAL_FIRST);
    }

    /** الرقم المقترح لممول الجمعية: ترقيم مستقل يبدأ من 100001 ولا يختلط بالخارجي. */
    public static function suggestedAssociationNumber(): int
    {
        return self::nextNumber(self::ASSOCIATION_FIRST, self::ASSOCIATION_FLOOR, self::ASSOCIATION_FIRST);
    }

    public static function suggestedFor(string $type): int
    {
        return $type === self::TYPE_ASSOCIATION ? self::suggestedAssociationNumber() : self::suggestedNumber();
    }

    private static function nextNumber(int $from, int $below, int $first): int
    {
        $max = fn (string $table) => (int) DB::table($table)
            ->whereRaw("financier_number REGEXP '^[0-9]+$'")
            ->whereRaw('CAST(financier_number AS UNSIGNED) >= ?', [$from])
            ->whereRaw('CAST(financier_number AS UNSIGNED) < ?', [$below])
            ->max(DB::raw('CAST(financier_number AS UNSIGNED)'));

        return max($max('financiers') + 1, $max('records') + 1, $first);
    }

    /** رقم التخصيص كما يُعرض: «1268 · 2026» لممول الجمعية، وفارغ للخارجي. */
    public function allocationLabel(): ?string
    {
        return $this->allocation_number ? $this->allocation_number.' · '.$this->allocation_year : null;
    }

    /** عدد السجلات المرتبطة برقم ممول، في كل الفروع والصفحات. */
    public static function recordsCountFor(int|string|null $number): int
    {
        return blank($number) ? 0 : DB::table('records')->where('financier_number', (string) $number)->count();
    }

    public static function numberExists(int|string|null $number): bool
    {
        return ! blank($number) && self::where('financier_number', (string) $number)->exists();
    }

    /** رقم الممول المرتبط بسجلات لا يمكن تغييره. */
    public function isNumberLocked(): bool
    {
        return self::recordsCountFor($this->financier_number) > 0;
    }

    /** ممول أُضيف برقم واسم فقط (من نموذج الحالة أو من أرقام السجلات) ولم تُستكمل بياناته. */
    public function isIncomplete(): bool
    {
        return is_null($this->amount_ils);
    }

    /**
     * عدد الحالات المسجلة والمنفذة وتكلفتها لكل رقم ممول (قراءة فقط؛ قيد الفرع يسري على المستخدم الحالي).
     * cost_total: مجموع تكلفة كل الحالات عدا التي في مرحلة «تم الرفض».
     * الأعمدة: financier_number, registered, done_count, cost_total.
     */
    public static function caseCounts(): Builder
    {
        return Record::query()
            ->selectRaw('records.financier_number, COUNT(*) as registered, SUM(CASE WHEN records.done = 1 THEN 1 ELSE 0 END) as done_count')
            ->selectRaw('SUM(CASE WHEN '.Record::stageSql().' <> ? THEN COALESCE(records.amount, 0) ELSE 0 END) as cost_total', [Record::STAGE_REJECTED])
            ->whereNotNull('records.financier_number')
            ->groupBy('records.financier_number');
    }

    /** سجلات لها رقم ممول غير موجود في جدول الممولين (قيد الفرع يسري على المستخدم الحالي). */
    public static function recordsWithoutFinancier(): Builder
    {
        return Record::query()
            ->whereNotNull('records.financier_number')
            ->whereRaw("TRIM(records.financier_number) <> ''")
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('financiers')
                ->whereColumn('financiers.financier_number', 'records.financier_number'));
    }
}
