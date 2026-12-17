<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    use HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'username',
        'last_activity',
        'super_admin',
        'branch_id',
        'column_profile_id',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }


    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function columnProfile(): BelongsTo
    {
        return $this->belongsTo(ColumnProfile::class);
    }

    /**
     * الأعمدة المسموحة سيرفريًا لجدول السجلات: null = بلا قيود.
     * القيد فقط لملف أعمدة «مقيّد» ولغير المدير العام. العمود name دائمًا مسموح.
     */
    public function allowedRecordColumns(): ?array
    {
        if ($this->super_admin) {
            return null;
        }
        $profile = $this->column_profile_id ? $this->columnProfile : null;

        return self::recordColumnsFor($this->isBranchUser(), $profile);
    }

    /** أعمدة مستخدم (غير مدير عام) بحسب كونه فرعاً وملف أعمدته؛ null = بلا قيود. */
    public static function recordColumnsFor(bool $isBranch, ?ColumnProfile $profile): ?array
    {
        if (! $isBranch && (! $profile || ! $profile->restricted)) {
            return null;
        }

        // مستخدم الفرع مقيّد دائماً، حتى بدون ملف أعمدة (الافتراضي: الأعمدة الأساسية)، ولا يرى الأعمدة المالية ولا الإقرار أبداً
        $columns = $profile ? $profile->validColumns() : ColumnProfile::GROUPS['أساسية'];
        if ($isBranch) {
            $columns = array_values(array_diff($columns, ColumnProfile::BRANCH_FORBIDDEN));
        }

        return array_merge(['name'], $columns);
    }

    /** هل العرض $view (من recordColumnsFor) ضمن ما يراه هذا المستخدم؟ */
    public function viewCovers(?array $view): bool
    {
        $own = $this->allowedRecordColumns();

        return $own === null || ($view !== null && array_diff($view, $own) === []);
    }

    /** الأعمدة المخفية افتراضيًا (لمن ليس لديه اختيار محفوظ) حسب ملف الأعمدة. */
    public function defaultHiddenRecordColumns(): array
    {
        if (! $this->column_profile_id || ! ($profile = $this->columnProfile)) {
            return [];
        }

        return array_values(array_diff(array_keys(ColumnProfile::COLUMNS), $profile->validColumns(), ColumnProfile::SHOWN_BY_DEFAULT));
    }

    public function isBranchUser(): bool
    {
        return ! is_null($this->branch_id);
    }

    public function roles() :HasMany
    {
        return $this->hasMany(RoleUser::class,'user_id','id');
    }

    /** كل الصلاحيات المعرّفة في data/abilities.php بصيغة section.ability. */
    public static function definedAbilities(): array
    {
        $defined = [];
        foreach (app('abilities') as $section => $abilities) {
            foreach (array_keys($abilities) as $ability) {
                if ($ability !== 'name') {
                    $defined[] = $section.'.'.$ability;
                }
            }
        }

        return $defined;
    }

    /** الصلاحيات المعرّفة التي يملكها المستخدم (المدير العام يملكها كلها)، وهي أيضاً ما يحق له منحه. */
    public function ownedAbilities(): array
    {
        if ($this->super_admin) {
            return self::definedAbilities();
        }

        return array_values(array_intersect(self::definedAbilities(), $this->roles->pluck('role_name')->all()));
    }

    /**
     * هل يحق لهذا المستخدم تعديل/حذف الآخر؟ (إضافةً لصلاحية العملية نفسها)
     * المدير العام لا يديره إلا مدير عام، ومستخدم الفرع محصور بفرعه،
     * ولا يدير أحد من يملك صلاحية ليست عنده أو يرى أعمدة أوسع من أعمدته (وإلا غيّر كلمة مروره ودخل بحسابه).
     */
    public function canManageUser(User $target): bool
    {
        if ($this->super_admin) {
            return true;
        }
        if ($target->super_admin) {
            return false;
        }
        if ($this->isBranchUser() && (int) $target->branch_id !== (int) $this->branch_id) {
            return false;
        }

        return array_diff($target->ownedAbilities(), $this->ownedAbilities()) === []
            && $this->viewCovers($target->allowedRecordColumns());
    }
}
