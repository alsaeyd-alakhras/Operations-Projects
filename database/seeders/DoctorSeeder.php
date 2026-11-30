<?php

namespace Database\Seeders;

use App\Models\Doctor;
use App\Models\Logs;
use App\Support\ArabicText;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * قائمة أطباء يافا المعتمدة وصيغها المدمجة (خطة الدفعة الأولى، القسم 5).
 * تُطبَّق مرة واحدة: بعد نجاحها تُسجَّل علامة في الأحداث، فإعادة التشغيل لا تكرر
 * ولا ترجع طبيباً حذفه المستخدم أو اسماً عدّله. لا يلمس records.
 *
 * php artisan db:seed --class=DoctorSeeder
 */
class DoctorSeeder extends Seeder
{
    /** نوع حدث العلامة في جدول logs. */
    public const LOG_TYPE = 'doctor-seeder';

    /** الاسم المعتمد => الصيغ المدمجة فيه. */
    public const DOCTORS = [
        'عبد الفتاح بدوان' => [],
        'عمرو أبو عمارة' => ['عمرو ابو عمارة', 'د عمرو ابو عمارة'],
        'اياد الجبري' => ['د اياد الجبري'],
        'نضال وشاح' => ['د نضال وشاح'],
        'ياسر الزعزوع' => [],
        'مروان الهباش' => [],
        'هشام الحداد' => [],
        'اياد الهليس' => [],
        'عوض أبو حسان' => ['عوض ابو حسان', 'عوض حسان', 'عوص حسان'],
        'اسماعيل نصار' => ['د اسماعيل نصار'],
        'عزام جبر' => [],
        'احمد الحاطي' => [],
        'أكرم أبو زعيتر' => ['اكرم ابو زعيتر', 'د اكرم ابو زعيتر', 'اكرم زعيتر'],
        'ياسر الزيناتي' => [],
        'محمد العديني' => [],
        'محمد الحويحي' => ['محمد حويحي', 'د محمد حويحي'],
        'عبد الحكيم شحادة' => ['عبد الكريم شحادة'],
        'ناصر مهاني' => [],
        'باسل الجديلي' => [],
        'محمود أبو عيطة' => ['محمود ابو عيطة'],
        'كرم الصليبي' => [],
        'محمد عسفة' => [],
        'بشير الحوراني' => [],
        'خليل خطاب' => [],
        'عيادة أبو حصيرة' => [],
        'محمد أبو موسى' => [],
        'باسم شلتوت' => [],
        'احمد الزيان' => [],
        'جمال أبو هلال' => [],
        'محمد أبو سلمية' => ['محمد ابو سلمية', 'محمد خالد أبو سلمية'],
        'ايمن عنبر' => [],
        'مؤمن العصار' => [],
        'محمد السرحي' => [],
        'اسامة حسن' => [],
        'اشرف جودة' => [],
        'محمد شاهين' => [],
        'ايمن المصري' => [],
        'ساهر حسين' => [],
        'محمد البلبيسي' => [],
        'حسن المبحوح' => [],
        'محمود مهاني' => [],
        'رشا نصار' => [],
        'محمد مطر' => [],
        'نسيم حميدة' => [],
        'ياسر أبو لوز' => [],
        'حازم كحيل' => [],
        'سليمان عبد الهادي' => [],
        'ماهر الزعانين' => [],
        'محمد الرنتيسي' => [],
        'احمد الحلاق' => [],
        'ايمن صيدم' => [],
        'بسام المصري' => [],
        'عماد صادق' => [],
        'محمد ابراهيم' => [],
        'محمد الهوبي' => [],
        'سامي أبو سنيمة' => [],
        'عيسى مسلم' => [],
        'عبد الله دلول' => [],
    ];

    public function run(): void
    {
        if (Logs::where('type', self::LOG_TYPE)->exists()) {
            $this->command?->info('قائمة الأطباء عُبئت من قبل: لم يتغير شيء.');

            return;
        }

        DB::transaction(function () {
            foreach (self::DOCTORS as $name => $merged) {
                $this->seedDoctor($name, $merged);
            }

            Logs::create([
                'type' => self::LOG_TYPE,
                'message' => 'تمت تعبئة قائمة أطباء يافا المعتمدة ('.count(self::DOCTORS).' طبيباً)',
                'user_name' => 'النظام',
            ]);
        });

        $this->command?->info('قائمة الأطباء: '.Doctor::count().' طبيباً.');
    }

    /**
     * طبيب واحد من القائمة. ما أضيف قبل التعبئة (من نموذج الحالة مثلاً) بأي صيغة منه يُستخدم
     * نفسه ويأخذ الاسم المعتمد، وإن وُجد أكثر من واحد يُدمجون فيه.
     */
    private function seedDoctor(string $name, array $merged): void
    {
        $existing = collect([$name, ...$merged])
            ->map(fn (string $spelling) => Doctor::findByName($spelling))
            ->filter()
            ->unique('id')
            ->values();

        $doctor = $existing->first() ?? new Doctor();
        foreach ($existing->slice(1) as $duplicate) {
            $doctor = $duplicate->mergeInto($doctor);
        }

        $aliases = array_merge($doctor->aliases ?? [], $doctor->exists ? [$doctor->name] : [], $merged);
        $doctor->name = $name;
        $doctor->aliases = array_values(array_diff(array_unique(array_map(ArabicText::squish(...), $aliases)), [$name]));
        $doctor->save();
    }
}
