<?php

namespace Tests\Feature;

use App\Models\Doctor;
use App\Models\Logs;
use Database\Seeders\DoctorSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class DoctorSeederTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * كل قيم records.doctor المختلفة في القاعدة المحلية (آخر سجل 2026-10-19) => الاسم المعتمد.
     * المستبعدة في EXCLUDED.
     */
    private const SPELLINGS = [
        'عبد الفتاح بدوان' => 'عبد الفتاح بدوان',
        'عمرو أبو عمارة' => 'عمرو أبو عمارة',
        'عمرو أبو عمارة ' => 'عمرو أبو عمارة',
        'عمرو ابو عمارة' => 'عمرو أبو عمارة',
        'د عمرو ابو عمارة' => 'عمرو أبو عمارة',
        'اياد الجبري' => 'اياد الجبري',
        'د اياد الجبري' => 'اياد الجبري',
        'نضال وشاح' => 'نضال وشاح',
        'د نضال وشاح' => 'نضال وشاح',
        'ياسر الزعزوع' => 'ياسر الزعزوع',
        'مروان الهباش' => 'مروان الهباش',
        'هشام الحداد' => 'هشام الحداد',
        'اياد الهليس' => 'اياد الهليس',
        'عزام جبر' => 'عزام جبر',
        'عوض أبو حسان' => 'عوض أبو حسان',
        'عوض ابو حسان' => 'عوض أبو حسان',
        'عوض حسان' => 'عوض أبو حسان',
        'عوض  حسان' => 'عوض أبو حسان',
        'عوص حسان' => 'عوض أبو حسان',
        'اسماعيل نصار' => 'اسماعيل نصار',
        'د اسماعيل نصار' => 'اسماعيل نصار',
        'احمد الحاطي' => 'احمد الحاطي',
        'احمد الحاطي ' => 'احمد الحاطي',
        'ياسر الزيناتي' => 'ياسر الزيناتي',
        'محمد العديني' => 'محمد العديني',
        'عبد الحكيم شحادة' => 'عبد الحكيم شحادة',
        'عبد الكريم شحادة' => 'عبد الحكيم شحادة',
        'محمد الحويحي' => 'محمد الحويحي',
        'محمد حويحي' => 'محمد الحويحي',
        'د محمد حويحي' => 'محمد الحويحي',
        'ناصر مهاني' => 'ناصر مهاني',
        'باسل الجديلي' => 'باسل الجديلي',
        'اكرم ابو زعيتر' => 'أكرم أبو زعيتر',
        'اكرم زعيتر' => 'أكرم أبو زعيتر',
        'د اكرم ابو زعيتر' => 'أكرم أبو زعيتر',
        'محمود أبو عيطة' => 'محمود أبو عيطة',
        'محمود ابو عيطة' => 'محمود أبو عيطة',
        'كرم الصليبي' => 'كرم الصليبي',
        'محمد عسفة' => 'محمد عسفة',
        'بشير الحوراني' => 'بشير الحوراني',
        'خليل خطاب' => 'خليل خطاب',
        'عيادة أبو حصيرة' => 'عيادة أبو حصيرة',
        'محمد ابو موسى' => 'محمد أبو موسى',
        'باسم شلتوت' => 'باسم شلتوت',
        'احمد الزيان' => 'احمد الزيان',
        'جمال أبو هلال' => 'جمال أبو هلال',
        'محمد أبو سلمية' => 'محمد أبو سلمية',
        'محمد ابو سلمية' => 'محمد أبو سلمية',
        'محمد خالد أبو سلمية' => 'محمد أبو سلمية',
        'ايمن عنبر' => 'ايمن عنبر',
        'مؤمن العصار' => 'مؤمن العصار',
        'محمد السرحي' => 'محمد السرحي',
        'اسامة حسن' => 'اسامة حسن',
        'اشرف جودة' => 'اشرف جودة',
        'محمد شاهين' => 'محمد شاهين',
        'ايمن المصري' => 'ايمن المصري',
        'ساهر حسين' => 'ساهر حسين',
        'محمد البلبيسي' => 'محمد البلبيسي',
        'حسن المبحوح' => 'حسن المبحوح',
        'محمود مهاني' => 'محمود مهاني',
        'رشا نصار' => 'رشا نصار',
        'محمد مطر' => 'محمد مطر',
        'نسيم حميدة' => 'نسيم حميدة',
        'ياسر ابو لوز' => 'ياسر أبو لوز',
        'حازم كحيل' => 'حازم كحيل',
        'سليمان عبد الهادي' => 'سليمان عبد الهادي',
        'ماهر الزعانين' => 'ماهر الزعانين',
        'محمد الرنتيسي' => 'محمد الرنتيسي',
        'احمد الحلاق' => 'احمد الحلاق',
        'ايمن صيدم' => 'ايمن صيدم',
        'بسام المصري' => 'بسام المصري',
        'د عبد الله دلول' => 'عبد الله دلول',
        'د.عيسى مسلم' => 'عيسى مسلم',
        'سامي أبو سنيمة' => 'سامي أبو سنيمة',
        'عماد صادق' => 'عماد صادق',
        'محمد ابراهيم' => 'محمد ابراهيم',
        'محمد الهوبي' => 'محمد الهوبي',
    ];

    /** ليست أسماء أطباء (خطة 5). */
    private const EXCLUDED = ['0', '700', '1500', 'مستشفى يافا', 'مرجع للمريض', 'كويتي', 'بصريات شمس', 'اسنان', 'سماعة', 'ابو اسامة'];

    protected function setUp(): void
    {
        parent::setUp();

        Doctor::query()->delete();
        Logs::where('type', DoctorSeeder::LOG_TYPE)->delete();
    }

    public function test_it_seeds_exactly_the_58_approved_doctors(): void
    {
        $this->seed(DoctorSeeder::class);

        $this->assertSame(58, Doctor::count());
        $this->assertEqualsCanonicalizing(array_unique(array_values(self::SPELLINGS)), Doctor::pluck('name')->all());

        $aliases = Doctor::all()->filter(fn (Doctor $d) => ! empty($d->aliases))->pluck('aliases', 'name')->all();
        $expected = array_filter(DoctorSeeder::DOCTORS);
        $this->assertCount(10, $expected);
        $this->assertEquals($expected, $aliases);
    }

    public function test_no_spelling_is_claimed_by_two_doctors(): void
    {
        $owners = [];
        foreach (DoctorSeeder::DOCTORS as $name => $merged) {
            foreach ([$name, ...$merged] as $spelling) {
                $owners[Doctor::normalize($spelling)][$name] = true;
            }
        }

        $this->assertEmpty(array_filter($owners, fn (array $names) => count($names) > 1));
    }

    public function test_every_spelling_in_the_records_resolves_to_a_seeded_doctor(): void
    {
        $this->seed(DoctorSeeder::class);
        $lookup = Doctor::lookup();

        foreach (self::SPELLINGS as $spelling => $name) {
            $this->assertSame($name, $lookup[Doctor::normalize($spelling)]['name'] ?? null, "«{$spelling}»");
        }
        foreach (self::EXCLUDED as $value) {
            $this->assertNull(Doctor::findByName($value), "«{$value}»");
        }
    }

    public function test_usage_counts_all_spellings_from_records(): void
    {
        $this->seed(DoctorSeeder::class);
        $before = array_sum(Doctor::usageCounts());

        foreach ([...array_keys(self::SPELLINGS), ...self::EXCLUDED] as $spelling) {
            $this->makeRecord(['doctor' => $spelling]);
        }

        $this->assertSame($before + count(self::SPELLINGS), array_sum(Doctor::usageCounts()));
        $this->assertSame(5, Doctor::usageCounts()[Doctor::findByName('عوض أبو حسان')->id]);
    }

    public function test_running_twice_changes_nothing(): void
    {
        $this->seed(DoctorSeeder::class);
        $first = $this->snapshot();

        $this->seed(DoctorSeeder::class);

        $this->assertSame($first, $this->snapshot());
        $this->assertSame(1, Logs::where('type', DoctorSeeder::LOG_TYPE)->count());
    }

    public function test_running_again_does_not_undo_user_edits(): void
    {
        $this->seed(DoctorSeeder::class);
        $this->actingAs($this->makeSuperAdmin());

        $deleted = Doctor::findByName('حسن المبحوح');
        $this->delete(route('doctors.destroy', $deleted))->assertSessionHasNoErrors();
        $renamed = Doctor::findByName('محمد العديني');
        $this->put(route('doctors.update', $renamed), ['name' => 'محمد خليل العديني'])->assertSessionHasNoErrors();
        $unmerged = Doctor::findByName('عبد الحكيم شحادة');
        $this->put(route('doctors.update', $unmerged), ['name' => $unmerged->name, 'remove_aliases' => ['عبد الكريم شحادة']])
            ->assertSessionHasNoErrors();
        $this->post(route('doctors.merge'), [
            'source_id' => Doctor::findByName('محمود مهاني')->id,
            'target_id' => Doctor::findByName('ناصر مهاني')->id,
        ])->assertSessionHasNoErrors();
        $edited = $this->snapshot();

        $this->seed(DoctorSeeder::class);

        $this->assertSame($edited, $this->snapshot());
        $this->assertNull(Doctor::findByName('حسن المبحوح'));
        $this->assertNull(Doctor::findByName('عبد الكريم شحادة'));
    }

    public function test_names_added_before_the_first_run_are_reused_not_duplicated(): void
    {
        $short = Doctor::findOrCreateByName('عوض حسان');
        Doctor::findOrCreateByName('عوص حسان');
        $plain = Doctor::findOrCreateByName('د محمد ابو موسى');
        $new = Doctor::findOrCreateByName('طبيب أضافه المستخدم');
        $record = $this->makeRecord(['doctor' => 'عوص حسان']);

        $this->seed(DoctorSeeder::class);

        $this->assertSame(59, Doctor::count());
        $awad = Doctor::findByName('عوض أبو حسان');
        $this->assertSame($short->id, $awad->id);
        $this->assertSame('عوض أبو حسان', $awad->name);
        foreach (['عوض حسان', 'عوص حسان'] as $spelling) {
            $this->assertSame($awad->id, Doctor::findByName($spelling)->id);
        }
        $this->assertSame('محمد أبو موسى', $plain->refresh()->name);
        $this->assertSame('طبيب أضافه المستخدم', $new->refresh()->name);
        $this->assertSame('عوص حسان', $this->freshRecord($record)->doctor);
    }

    private function snapshot(): array
    {
        return Doctor::orderBy('id')->get()->map(fn (Doctor $d) => [$d->id, $d->name, $d->aliases])->all();
    }
}
