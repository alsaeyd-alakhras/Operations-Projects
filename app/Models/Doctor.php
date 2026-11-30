<?php

namespace App\Models;

use App\Support\ArabicText;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * قائمة أطباء يافا (خطة 2.3). records.doctor يبقى نصاً: تغيير الاسم أو الدمج لا يلمس السجلات.
 * name_normalized صيغة المقارنة الفريدة، وaliases الصيغ المدمجة (كما كُتبت).
 */
class Doctor extends Model
{
    /** بادئة «د» / «دكتور»: تتبعها نقطة أو مسافة، حتى لا يُقص اسم يبدأ بحرف الدال. */
    private const TITLE_PREFIX = '/^(?:(?:ال)?دكتور[ةه]?|د)(?:\s*[.\/]\s*|\s+)/u';

    protected $fillable = ['name', 'aliases', 'created_by'];

    protected function casts(): array
    {
        return ['aliases' => 'array'];
    }

    protected static function booted(): void
    {
        static::saving(function (Doctor $doctor) {
            $doctor->name = self::cleanName($doctor->name);
            $doctor->name_normalized = self::normalize($doctor->name);
        });
    }

    /** الاسم للعرض والحفظ: بلا فراغات زائدة ولا لقب. */
    public static function cleanName(?string $name): string
    {
        $name = ArabicText::squish($name);
        do {
            $name = preg_replace(self::TITLE_PREFIX, '', $name, 1, $count);
        } while ($count > 0);

        return $name;
    }

    /** صيغة المقارنة: تتجاهل «أ/ا» (ومنها «أبو/ابو») وبادئة «د»/«دكتور». */
    public static function normalize(?string $name): string
    {
        return mb_strtolower(ArabicText::normalize(self::cleanName($name)));
    }

    /** الاسم المعتمد مع الصيغ المدمجة. */
    public function variants(): array
    {
        return array_values(array_unique(array_merge([$this->name], $this->aliases ?? [])));
    }

    /** الصيغة الموحدة (للاسم ولكل صيغة مدمجة) => ['id' => , 'name' => ]. */
    public static function lookup(): array
    {
        $doctors = self::orderBy('id')->get();
        $lookup = [];
        // الأسماء المعتمدة أولاً ثم الصيغ المدمجة، فلا تغلب صيغةٌ اسماً معتمداً
        foreach ($doctors as $doctor) {
            $lookup[$doctor->name_normalized] = ['id' => $doctor->id, 'name' => $doctor->name];
        }
        foreach ($doctors as $doctor) {
            foreach ($doctor->aliases ?? [] as $alias) {
                $lookup += [self::normalize($alias) => ['id' => $doctor->id, 'name' => $doctor->name]];
            }
        }

        return $lookup;
    }

    public static function findByName(?string $name): ?self
    {
        $key = self::normalize($name);
        $match = $key === '' ? null : (self::lookup()[$key] ?? null);

        return $match ? self::find($match['id']) : null;
    }

    /** الموجود (بالاسم أو بصيغة مدمجة) أو طبيب جديد؛ null للاسم الفارغ. لا يغير نص السجل. */
    public static function findOrCreateByName(?string $name, ?int $userId = null): ?self
    {
        if (self::normalize($name) === '') {
            return null;
        }
        if ($existing = self::findByName($name)) {
            return $existing;
        }

        try {
            return self::create(['name' => $name, 'created_by' => $userId]);
        } catch (UniqueConstraintViolationException) {
            return self::findByName($name);
        }
    }

    /** الاسم المعتمد لنص مكتوب في سجل (أو النص نفسه إن لم يُعرف). مرّر lookup() عند التكرار. */
    public static function canonicalName(?string $raw, ?array $lookup = null): string
    {
        $lookup ??= self::lookup();

        return $lookup[self::normalize($raw)]['name'] ?? ArabicText::squish($raw);
    }

    /** id => عدد السجلات (يشمل الصيغ المدمجة، كل الفروع والصفحات). */
    public static function usageCounts(): array
    {
        $lookup = self::lookup();
        $counts = [];
        $rows = DB::table('records')->whereNotNull('doctor')->selectRaw('doctor, COUNT(*) as aggregate')->groupBy('doctor')->get();
        foreach ($rows as $row) {
            if ($match = $lookup[self::normalize($row->doctor)] ?? null) {
                $counts[$match['id']] = ($counts[$match['id']] ?? 0) + (int) $row->aggregate;
            }
        }

        return $counts;
    }

    /** دمج هذا الطبيب في $target: اسمه وصيغه تصير صيغاً للهدف ثم يُحذف. السجلات لا تتغير. */
    public function mergeInto(Doctor $target): Doctor
    {
        if ($this->is($target)) {
            throw new InvalidArgumentException('لا يمكن دمج الطبيب في نفسه');
        }

        return DB::transaction(function () use ($target) {
            $aliases = array_merge($target->aliases ?? [], $this->variants());
            $target->aliases = array_values(array_diff(array_unique($aliases), [$target->name]));
            $this->delete();
            $target->save();

            return $target;
        });
    }
}
