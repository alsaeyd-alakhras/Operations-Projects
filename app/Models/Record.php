<?php

namespace App\Models;

use App\Observers\RecordObserver;
use App\Services\RecordWorkflow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class Record extends Model
{
    use HasFactory;

    public const DISPLACEMENT_STATUSES = [
        'displaced_tent' => 'نازح يعيش في خيمة أو مركز إيواء',
        'displaced_rented' => 'نازح في سكن مستأجر متراكم عليه الإيجار',
        'resident_damaged' => 'مقيم في منزله متضرر جزئيًا',
        'resident_safe' => 'مقيم في منزل سليم',
    ];

    public const MANAGEMENT_STATUSES = [
        'pending' => 'قيد الانتظار',
        'approved' => 'موافق',
        'rejected' => 'مرفوض',
    ];

    /** قيم الإدارة التي تُعد قراراً («قيد الانتظار» ليست قراراً). */
    public const MANAGEMENT_DECISIONS = ['approved', 'rejected'];

    public const INCOME_STATUSES = [
        'unemployed' => 'عاطل عن العمل',
        'gaza_gov_or_daily' => 'موظف في حكومة غزة أو عامل يومي',
        'mid_income' => 'موظف متوسط الدخل',
        'stable_income' => 'صاحب دخل مستقر وكافٍ',
        'orphan' => 'يتيم',
    ];

    public const FAMILY_BURDENS = [
        'high' => 'عبء اجتماعي مرتفع',
        'medium' => 'عبء اجتماعي متوسط',
        'none' => 'لا يوجد عبء خاص',
    ];

    /** جهة الترشيح. القيمة الفارغة = سجل قديم (كل سجل جديد يأخذ قيمة). */
    public const NOMINATION_SOURCES = [
        'yafa_secretariat' => 'سكرتاريا يافا',
        'institution' => 'مؤسسة',
    ];

    public const SOURCE_SECRETARIAT = 'yafa_secretariat';

    public const SOURCE_INSTITUTION = 'institution';

    public const STAGE_NEW = 'new';

    public const STAGE_NOMINATION = 'nomination';

    public const STAGE_DONE = 'done';

    public const STAGE_REJECTED = 'rejected';

    public const STAGE_ARCHIVED = 'archived';

    /** منفذة، وصُرف للطبيب، وقُبض مبلغها من الممول. */
    public const STAGE_COMPLETED = 'completed';

    /** صفحات المراحل (المفتاح => التسمية) بترتيب عرضها. */
    public const STAGES = [
        self::STAGE_NEW => 'جديد',
        self::STAGE_NOMINATION => 'الترشيح',
        self::STAGE_DONE => 'تم التنفيذ',
        self::STAGE_COMPLETED => 'مكتملة',
        self::STAGE_REJECTED => 'تم الرفض',
        self::STAGE_ARCHIVED => 'الأرشيف',
    ];

    public const STAGE_ROUTES = [
        self::STAGE_NEW => 'records.index',
        self::STAGE_NOMINATION => 'records.nomination',
        self::STAGE_DONE => 'records.done',
        self::STAGE_COMPLETED => 'records.completed',
        self::STAGE_REJECTED => 'records.rejected',
        self::STAGE_ARCHIVED => 'records.archived',
    ];

    /** قيمة اختيار السنة الافتراضية في الجدول: من config('records.default_from_year') فما بعد. */
    public const YEAR_RECENT = 'recent';

    /** ترتيب التبويبات («تم الرفض» بعد «الأرشيف»)؛ ترتيب STAGES نفسه تعتمد عليه الإحصائيات والبحث. */
    public const TAB_ORDER = [self::STAGE_NEW, self::STAGE_NOMINATION, self::STAGE_DONE, self::STAGE_COMPLETED, self::STAGE_ARCHIVED, self::STAGE_REJECTED, self::PAGE_ALL];

    /** صفحات تعرض كل السنوات افتراضياً: «مكتملة» سجلّ منتهٍ، وأغلبه من سنوات سابقة. */
    public const ALL_YEARS_STAGES = [self::STAGE_COMPLETED];

    /** أول سنة في العرض الافتراضي لصفحة؛ 0 = بلا حد. */
    public static function defaultFromYear(): int
    {
        return max(0, (int) config('records.default_from_year'));
    }

    /** حد العرض الافتراضي: من أول السنة المحددة فما بعد، والحالات بلا تاريخ تبقى ظاهرة. */
    public function scopeRecent(Builder $query): Builder
    {
        $year = self::defaultFromYear();
        if ($year === 0) {
            return $query;
        }
        $column = $query->getModel()->getTable().'.date';

        // «بلا تاريخ»: NULL أو التاريخ الصفري 0000-00-00 (العمود NOT NULL في المخطط)
        return $query->where(fn (Builder $q) => $q->where($column, '>=', $year.'-01-01')
            ->orWhere($column, '<', '1000-01-01')
            ->orWhereNull($column));
    }

    /** صفحة «الكل»: عرض لكل المراحل معاً، وليست مرحلة (لا تدخل في STAGES ولا في الأعداد). */
    public const PAGE_ALL = 'all';

    /** صفحات الجدول بترتيب تبويباتها: المراحل ثم «الكل». */
    public const PAGE_LABELS = self::STAGES + [self::PAGE_ALL => 'الكل'];

    public const PAGE_ROUTES = self::STAGE_ROUTES + [self::PAGE_ALL => 'records.all'];

    /** عمودا صفحة «الكل»، محسوبان من المرحلة فلا يقيدهما ملف الأعمدة. */
    public const PAGE_ALL_COLUMNS = ['page_stage', 'archive_state'];

    /** أسباب إغلاق الحالة (الأرشيف). «أخرى» تلزمها ملاحظة. */
    public const CLOSURE_REASONS = [
        'martyr' => 'استشهاد',
        'death' => 'وفاة',
        'done_outside' => 'أُجريت العملية خارج المشروع',
        'travelled' => 'سافر للعلاج',
        'not_needed' => 'لم يعد بحاجة للعملية',
        'unreachable' => 'تعذّر التواصل',
        'declined' => 'المريض اعتذر أو رفض',
        'other' => 'أخرى',
    ];

    public const CLOSURE_OTHER = 'other';

    /** تسمية الحالات المغلقة قبل إلزام السبب. */
    public const CLOSURE_UNKNOWN_LABEL = 'غير محدد (سابق)';

    /** لا تتغير على حالة صُرف لها إلا بعد إلغاء الصرف. */
    public const PAID_LOCKED_FIELDS = ['done', 'archived', 'financier_number', 'amount', 'doctor_share', 'doctor'];

    public const PAID_LOCK_MESSAGE = 'الحالة صُرف لها للطبيب، ألغِ الصرف أولاً';

    /** شرائح «تم التنفيذ»: قيمة طلب payment. */
    public const PAYMENT_FILTERS = [
        'unfunded' => 'لم يُقبض من الممول',
        'ready' => 'تم القبض ولم يُصرف',
    ];

    /** حقل «خاص» مخفي حالياً (config/records.php)؛ كل ما يخصه في الواجهة والتقارير يمر من هنا. */
    public static function showsPrivate(): bool
    {
        return (bool) config('records.show_private', false);
    }

    /** حقول المسار: لا تُكتب من الطلبات إلا عبر RecordWorkflow. */
    public const WORKFLOW_FIELDS = ['done', 'branch_id', 'eligible', 'branch_notes', 'management_status', 'management_notes', 'nomination_source'];

    public const CONSENT_DISK = 'local';

    public const CONSENT_DIRECTORY = 'consents';

    /** قيم لا يراها ولا يكتبها إلا من يملك records.financial (التكلفة وطبيب التخدير خارجها). */
    public const FINANCIAL_FIELDS = ['doctor_share', 'anesthesiologists_share', 'bed', 'private'];

    protected $fillable = [
        'done', //2
        'date',
        'name',
        'financier_number',
        'age',
        'patient_ID',
        'phone_number1',
        'phone_number2',
        'operation',
        'doctor',
        'amount',
        'doctor_share',
        'anesthesia',
        'anesthesiologists_share',
        'bed',
        'private',
        'notes',
        'notes_2',
        'user_name',
        'user_id',
        'address',
        'displacement_address',
        'displacement_status',
        'income_status',
        'family_burden',
        'distributed',
        'branch_id',
        'eligible',
        'branch_notes',
        'management_status',
        'management_notes',
        'nomination_source',
    ];

    // done_at / done_by يختمهما الموديل، وأعمدة الإقرار تُكتب عبر replaceConsent فقط (ليست fillable)

    /** مسار الملف لا يخرج للواجهة أبداً؛ يُفتح من route يفحص الصلاحية. */
    protected $hidden = ['consent_path', 'identity_path', 'other_path'];

    protected $casts = [
        'distributed' => 'boolean',
        'eligible' => 'boolean',
        'done_at' => 'datetime',
        'closed_at' => 'datetime',
        'paid_amount' => 'integer',
        'consent_uploaded_at' => 'datetime',
        'identity_uploaded_at' => 'datetime',
        'other_uploaded_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function disbursement(): BelongsTo
    {
        return $this->belongsTo(Disbursement::class);
    }

    // ===== الإغلاق والصرف والقبض =====

    public function getClosureReasonLabelAttribute(): ?string
    {
        if (! $this->isArchived()) {
            return null;
        }

        return self::CLOSURE_REASONS[$this->closure_reason] ?? self::CLOSURE_UNKNOWN_LABEL;
    }

    public function isPaid(): bool
    {
        return ! is_null($this->disbursement_id);
    }

    /** قبض المال من الممول: خيار «دفع المشروع (قبض المال)» على ممول رقم الحالة. */
    public function isFunded(): bool
    {
        return ! blank($this->financier_number) && isset(self::fundedNumbers()[(string) $this->financier_number]);
    }

    /** أرقام الممولين المقبوضة، مخزنة على التطبيق للطلب الواحد (Financier يمسحها عند أي تغيير). */
    private static function fundedNumbers(): array
    {
        if (! app()->bound('records.funded-numbers')) {
            app()->instance('records.funded-numbers', Financier::query()->where('push_project', 1)->pluck('financier_number')->flip()->all());
        }

        return app('records.funded-numbers');
    }

    public static function forgetFundedNumbers(): void
    {
        app()->forgetInstance('records.funded-numbers');
    }

    /** شرط SQL لقبض المال (نظير isFunded). */
    public static function fundedSql(string $table = 'records'): string
    {
        return "EXISTS (SELECT 1 FROM financiers AS funded WHERE funded.financier_number = {$table}.financier_number AND funded.push_project = 1)";
    }

    /** شرائح الصرف: قيمة غير معروفة لا تقيّد شيئاً. */
    public function scopePayment(Builder $query, ?string $payment): Builder
    {
        $table = $query->getModel()->getTable();

        return match ($payment) {
            'unfunded' => $query->whereRaw('NOT '.self::fundedSql($table)),
            'ready' => $query->whereNull($table.'.disbursement_id')->whereRaw(self::fundedSql($table)),
            default => $query,
        };
    }

    public function getEligibleLabelAttribute(): string
    {
        return is_null($this->eligible) ? 'لم يُحدد' : ($this->eligible ? 'نعم' : 'لا');
    }

    public function getDisplacementStatusLabelAttribute(): ?string
    {
        return self::DISPLACEMENT_STATUSES[$this->displacement_status] ?? null;
    }

    public function getManagementStatusLabelAttribute(): string
    {
        return self::MANAGEMENT_STATUSES[$this->management_status] ?? 'لم يحدد';
    }

    public function getIncomeStatusLabelAttribute(): ?string
    {
        return self::INCOME_STATUSES[$this->income_status] ?? null;
    }

    public function getFamilyBurdenLabelAttribute(): ?string
    {
        return self::FAMILY_BURDENS[$this->family_burden] ?? null;
    }

    public function getDistributedLabelAttribute(): ?string
    {
        return is_null($this->distributed) ? null : ($this->distributed ? 'نعم' : 'لا');
    }

    public function getNominationSourceLabelAttribute(): ?string
    {
        return self::NOMINATION_SOURCES[$this->nomination_source] ?? null;
    }

    // ===== المراحل (تُحسب من الحقول ولا تُخزن) =====

    /** صفحة السجل: $record->stage. يطابق stageSql() قاعدة بقاعدة (خطة 1.1). */
    public function getStageAttribute(): string
    {
        return match (true) {
            $this->isArchived() => self::STAGE_ARCHIVED,
            $this->isDone() && $this->isPaid() && $this->isFunded() => self::STAGE_COMPLETED,
            $this->isDone() => self::STAGE_DONE,
            $this->managementDecision() === 'rejected' => self::STAGE_REJECTED,
            $this->managementDecision() === 'approved' => self::STAGE_NOMINATION,
            $this->branchReplied() => $this->eligible ? self::STAGE_NOMINATION : self::STAGE_REJECTED,
            default => self::STAGE_NEW,
        };
    }

    public function getStageLabelAttribute(): string
    {
        return self::STAGES[$this->stage];
    }

    /** تعبير SQL الوحيد للمرحلة؛ أول قاعدة تنطبق تحسم. */
    public static function stageSql(string $table = 'records'): string
    {
        return "(CASE WHEN {$table}.archived = 1 THEN 'archived'"
            ." WHEN {$table}.done = 1 AND {$table}.disbursement_id IS NOT NULL AND ".self::fundedSql($table)." THEN 'completed'"
            ." WHEN {$table}.done = 1 THEN 'done'"
            ." WHEN {$table}.management_status = 'rejected' THEN 'rejected'"
            ." WHEN {$table}.management_status = 'approved' THEN 'nomination'"
            ." WHEN {$table}.eligible = 0 THEN 'rejected'"
            ." WHEN {$table}.eligible = 1 THEN 'nomination'"
            ." ELSE 'new' END)";
    }

    /** Record::query()->stage('nomination') */
    public function scopeStage(Builder $query, string $stage): Builder
    {
        return $query->whereRaw(self::stageSql($query->getModel()->getTable()).' = ?', [$stage]);
    }

    /**
     * عدد السجلات في كل صفحة (كل المفاتيح موجودة ولو بصفر).
     * يقبل استعلاماً مفلتراً (فرع، فترة...) ولا يغيره.
     *
     * @return array<string, int>
     */
    public static function stageCounts(?Builder $query = null): array
    {
        $query = $query ? clone $query : self::query();
        $sql = self::stageSql($query->getModel()->getTable());
        $counts = $query->toBase()->reorder()
            ->select([])
            ->selectRaw($sql.' as record_stage, COUNT(*) as aggregate')
            ->groupByRaw('record_stage')
            ->pluck('aggregate', 'record_stage');

        return collect(self::STAGES)->map(fn ($label, $stage) => (int) ($counts[$stage] ?? 0))->all();
    }

    // ===== حالة السجل (دوال القواعد؛ التطبيق في App\Services\RecordWorkflow) =====

    /** سجل قديم: جهة الترشيح فارغة. */
    public function isLegacy(): bool
    {
        return blank($this->nomination_source);
    }

    public function hasBranch(): bool
    {
        return ! blank($this->branch_id);
    }

    /** رد المكتب = تحديد «يستحق» (نعم أو لا). */
    public function branchReplied(): bool
    {
        return ! is_null($this->eligible);
    }

    /** approved | rejected | null (الفارغ و«قيد الانتظار» ليسا قراراً). */
    public function managementDecision(): ?string
    {
        return in_array($this->management_status, self::MANAGEMENT_DECISIONS, true) ? $this->management_status : null;
    }

    public function isDone(): bool
    {
        return (bool) $this->done;
    }

    public function isArchived(): bool
    {
        return (int) $this->archived === 1;
    }

    public function canBeMarkedDone(): bool
    {
        return RecordWorkflow::markDoneBlock($this) === null;
    }

    public function managementCanDecide(): bool
    {
        return RecordWorkflow::decisionBlock($this) === null;
    }

    public function branchCanEdit(): bool
    {
        return RecordWorkflow::branchReplyBlock($this) === null;
    }

    public function isBranchFieldLocked(): bool
    {
        return RecordWorkflow::branchChangeBlock($this) !== null;
    }

    // ===== ملف الإقرار =====

    public function hasConsent(): bool
    {
        return ! blank($this->consent_path);
    }

    public function getConsentLabelAttribute(): string
    {
        return $this->hasConsent() ? 'مرفوع' : 'لم يُرفع';
    }

    /** المشاهدة لكل من يرى السجلات وعمود الإقرار مسموح له، عدا الفروع. */
    public static function userCanViewConsent(User $user): bool
    {
        if ($user->isBranchUser() || ! $user->can('view', self::class)) {
            return false;
        }
        $allowed = $user->allowedRecordColumns();

        return $allowed === null || in_array('consent', $allowed, true);
    }

    /** الرفع والاستبدال: صلاحية records.consent أو «تمت» (من يحدد التنفيذ يرفق ملف الخروج)، لغير الفروع، وليس في الأرشيف. */
    public function userCanUploadConsent(User $user): bool
    {
        return ! $user->isBranchUser() && ! $this->isArchived()
            && ($user->can('consent', self::class) || $user->can('done', self::class));
    }

    /**
     * أنواع ملفات الحالة: النوع => [التسمية، بادئة الأعمدة]. ملف الخروج هو ملف الإقرار القائم (consent_*)
     * وهو الإلزامي عند «تمت»، والآخران اختياريان.
     */
    public const FILE_TYPES = [
        'exit' => ['label' => 'ملف الخروج', 'prefix' => 'consent'],
        'identity' => ['label' => 'ملف الهوية', 'prefix' => 'identity'],
        'other' => ['label' => 'أخرى', 'prefix' => 'other'],
    ];

    public static function fileTypeOrFail(string $type): string
    {
        abort_unless(isset(self::FILE_TYPES[$type]), 404);

        return $type;
    }

    public function hasFile(string $type): bool
    {
        return ! blank($this->getAttribute(self::FILE_TYPES[$type]['prefix'].'_path'));
    }

    /** عدد الملفات المرفوعة (0-3). */
    public function filesCount(): int
    {
        return count(array_filter(array_keys(self::FILE_TYPES), fn (string $type) => $this->hasFile($type)));
    }

    /** مفاتيح صف الجدول الخاصة بالإقرار/الملفات (كلها null لمن لا يحق له). */
    public function consentRowData(User $user): array
    {
        $canView = self::userCanViewConsent($user);

        return [
            'consent' => $canView ? $this->consent_label : null,
            'consent_url' => $canView && $this->hasConsent() ? route('records.consent.show', $this->getKey()) : null,
            'consent_upload_url' => $this->userCanUploadConsent($user) ? route('records.consent.store', $this->getKey()) : null,
            'has_exit_file' => ($canView || $this->userCanUploadConsent($user)) ? $this->hasFile('exit') : null,
            'files_count' => $canView ? $this->filesCount() : null,
            'files_url' => $canView ? route('records.files.index', $this->getKey()) : null,
        ];
    }

    /** تفاصيل الملفات للنافذة الصغيرة: لكل نوع الاسم ومن رفعه ومتى ورابط الفتح. */
    public function filesDetail(User $user): array
    {
        $canView = self::userCanViewConsent($user);
        $canUpload = $this->userCanUploadConsent($user);
        $uploaders = User::query()->whereIn('id', array_filter([
            $this->consent_uploaded_by, $this->identity_uploaded_by, $this->other_uploaded_by, $this->done_by,
        ]))->pluck('name', 'id');

        $files = [];
        foreach (self::FILE_TYPES as $type => $meta) {
            $prefix = $meta['prefix'];
            $has = $this->hasFile($type);
            $files[] = [
                'type' => $type,
                'label' => $meta['label'],
                'required' => $type === 'exit',
                'uploaded' => $has,
                'name' => $has ? $this->getAttribute($prefix.'_name') : null,
                'by' => $has ? ($uploaders[$this->getAttribute($prefix.'_uploaded_by')] ?? null) : null,
                'at' => $has ? $this->getAttribute($prefix.'_uploaded_at')?->format('Y-m-d H:i') : null,
                'url' => $canView && $has ? route('records.files.show', [$this->getKey(), $type]) : null,
                'upload_url' => $canUpload ? route('records.files.store', [$this->getKey(), $type]) : null,
            ];
        }

        return [
            'record_id' => $this->getKey(),
            'files' => $files,
            'done' => $this->isDone(),
            'done_by' => $this->isDone() ? ($uploaders[$this->done_by] ?? null) : null,
            'done_at' => $this->isDone() ? $this->done_at?->format('Y-m-d H:i') : null,
        ];
    }

    /** تسجيل ملف الخروج (الإقرار) المرفوع. */
    public function replaceConsent(string $path, string $originalName, ?int $userId): bool
    {
        return $this->replaceFile('exit', $path, $originalName, $userId);
    }

    /** تسجيل ملف مرفوع (محفوظ مسبقاً على CONSENT_DISK) من نوع معين وحذف السابق. */
    public function replaceFile(string $type, string $path, string $originalName, ?int $userId): bool
    {
        $prefix = self::FILE_TYPES[$type]['prefix'];
        $old = $this->getAttribute($prefix.'_path');
        $saved = $this->forceFill([
            $prefix.'_path' => $path,
            $prefix.'_name' => mb_substr($originalName, 0, 255),
            $prefix.'_uploaded_at' => now(),
            $prefix.'_uploaded_by' => $userId,
        ])->save();

        if ($saved && $old && $old !== $path) {
            Storage::disk(self::CONSENT_DISK)->delete($old);
        }

        return $saved;
    }

    public function deleteConsentFile(): void
    {
        foreach (self::FILE_TYPES as $type => $meta) {
            $path = $this->getAttribute($meta['prefix'].'_path');
            if ($path) {
                Storage::disk(self::CONSENT_DISK)->delete($path);
            }
        }
    }

    protected static function boot()
    {
        parent::boot();

        // يوزر الفرع يرى سجلات فرعه فقط
        static::addGlobalScope('branch', function (Builder $query) {
            $user = Auth::user();
            if ($user && $user->branch_id) {
                $query->where($query->getModel()->getTable() . '.branch_id', $user->branch_id);
            }
        });

        // كل سجل جديد يأخذ جهة ترشيح، فلا يُعامل كسجل قديم مهما كان مصدر الإضافة
        static::creating(function (Record $record) {
            if (blank($record->nomination_source)) {
                $record->nomination_source = self::SOURCE_SECRETARIAT;
            }
        });

        // ختم «تمت» ووقتها عند تغيرها
        static::saving(function (Record $record) {
            if (! $record->isDirty('done') || (! $record->exists && ! $record->done)) {
                return;
            }
            $record->done_at = $record->done ? now() : null;
            $record->done_by = $record->done ? Auth::id() : null;
        });

        // المصروف له مقفل: كل طرق الكتابة (النافذة، الجدول، الأرشفة) تمر من هنا
        static::saving(function (Record $record) {
            if ($record->exists && ! is_null($record->getOriginal('disbursement_id')) && ! is_null($record->disbursement_id)
                && $record->isDirty(self::PAID_LOCKED_FIELDS)) {
                $field = array_key_first(array_intersect_key($record->getDirty(), array_flip(self::PAID_LOCKED_FIELDS)));
                throw ValidationException::withMessages([$field => self::PAID_LOCK_MESSAGE]);
            }
        });

        static::deleting(function (Record $record) {
            if ($record->isPaid()) {
                throw ValidationException::withMessages(['disbursement' => self::PAID_LOCK_MESSAGE]);
            }
        });

        // حذف السجل يحذف ملف إقراره
        static::deleted(fn (Record $record) => $record->deleteConsentFile());

        // تسجيل الـ Observer
        static::observe(RecordObserver::class);
    }
}
