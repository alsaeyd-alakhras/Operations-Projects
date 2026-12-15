<?php

namespace App\Services\RecordImport;

use App\Models\Doctor;
use App\Models\Financier;
use App\Models\Logs;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordWorkflow;
use App\Support\ArabicText;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * الكتابة الوحيدة في الاستيراد، بعد التأكيد: المؤسسة، ثم السجلات في «جديد» بجهة ترشيح «مؤسسة»،
 * ثم الأطباء الجدد. كلها في معاملة واحدة: إما كلها أو لا شيء.
 */
class RecordImporter
{
    public const NEW_ORGANISATION = 'new';

    public const EXISTING_ORGANISATION = 'existing';

    public function __construct(private readonly RecordWorkflow $workflow)
    {
    }

    /**
     * المؤسسة المختارة عند التأكيد: ممول موجود، أو اسم ورقم لممول جديد (بشروط إضافتها من نموذج الحالة).
     * لا يكتب شيئاً.
     *
     * @return array{new: bool, number: string, name: string}
     *
     * @throws ValidationException
     */
    public function organisation(array $input, bool $mayAdd): array
    {
        if (($input['organisation_mode'] ?? self::EXISTING_ORGANISATION) !== self::NEW_ORGANISATION) {
            $number = $input['financier_number'] ?? null;
            $financier = is_string($number) && $number !== '' ? Financier::where('financier_number', $number)->first() : null;
            if (! $financier) {
                $this->fail('financier_number', 'اختر المؤسسة التي رشحت هذه الحالات');
            }

            return ['new' => false, 'number' => (string) $financier->financier_number, 'name' => (string) $financier->name];
        }

        if (! $mayAdd) {
            $this->fail('organisation_name', 'إضافة مؤسسة جديدة تحتاج صلاحية على اسم الممول ورقمه');
        }
        $data = Validator::make([
            'organisation_name' => is_string($input['organisation_name'] ?? null) ? ArabicText::squish($input['organisation_name']) : null,
            'organisation_number' => is_string($input['organisation_number'] ?? null) ? ImportValues::digits(trim($input['organisation_number'])) : null,
        ], [
            // أقصر من العمود لأن اسمها يُكتب داخل رسالة الحدث
            'organisation_name' => ['required', 'string', 'max:200'],
            'organisation_number' => ['required', 'integer', 'min:1', 'max:'.(Financier::ASSOCIATION_FLOOR - 1)],
        ], [
            'required' => 'حقل «:attribute» مطلوب',
            'integer' => 'حقل «:attribute» يجب أن يكون رقماً صحيحاً',
            'min' => 'حقل «:attribute» يجب أن يكون أكبر من صفر',
            'max' => 'قيمة «:attribute» أكبر أو أطول من المسموح',
            'organisation_number.max' => 'رقم الممول الخارجي أقل من '.Financier::ASSOCIATION_FLOOR.' (الأرقام الأكبر لممولي الجمعية)',
        ], ['organisation_name' => 'اسم المؤسسة', 'organisation_number' => 'رقم الممول'])->validate();

        $number = (string) (int) $data['organisation_number'];
        if ($existing = Financier::where('financier_number', $number)->first()) {
            $this->fail('organisation_number', 'الرقم '.$number.' مستخدم للممول «'.$existing->name.'»');
        }
        $key = ArabicText::normalize($data['organisation_name']);
        $same = Financier::get(['financier_number', 'name'])->first(fn (Financier $financier) => ArabicText::normalize($financier->name) === $key);
        if ($same) {
            $this->fail('organisation_name', 'المؤسسة موجودة باسم «'.$same->name.'» برقم '.$same->financier_number.'، اخترها من القائمة');
        }
        $count = Financier::recordsCountFor($number);
        if ($count > 0 && empty($input['organisation_confirmed'])) {
            $this->fail('organisation_confirmed', 'الرقم '.$number.' مستخدم في '.$count.' من السجلات بدون ممول، وستُحسب كلها على هذه المؤسسة');
        }

        return ['new' => true, 'number' => $number, 'name' => $data['organisation_name']];
    }

    /**
     * @param  array<int, array>  $rows  صفوف ImportAnalyzer الصحيحة
     * @return array{count: int, organisation: string, number: string, newOrganisation: bool, newDoctors: int}
     */
    public function import(array $rows, array $organisation, User $user, string $fileName): array
    {
        return DB::transaction(function () use ($rows, $organisation, $user, $fileName) {
            if ($organisation['new']) {
                $financier = Financier::create(['financier_number' => $organisation['number'], 'name' => $organisation['name']]);
                $this->log($user, 'تم اضافة ممول جديد [ '.$financier->name.' ]');
            }

            $doctors = [];
            foreach ($rows as $data) {
                $data = $this->workflow->newRecordAttributes([
                    'nomination_source' => Record::SOURCE_INSTITUTION,
                    'financier_number' => $organisation['number'],
                    // بلا صلاحية «تاريخ السجل»: تاريخ اليوم
                    'date' => $data['date'] ?? Carbon::now()->format('Y-m-d'),
                ] + $data);
                $record = Record::create($data + ['user_id' => $user->id, 'user_name' => $user->name]);
                if (filled($record->doctor)) {
                    $doctors[Doctor::normalize($record->doctor)] ??= $record->doctor;
                }
            }

            $known = Doctor::lookup();
            $newDoctors = array_diff_key($doctors, $known);
            foreach ($newDoctors as $name) {
                Doctor::findOrCreateByName($name, $user->id);
            }

            $this->log($user, mb_substr('تم استيراد '.count($rows).' حالة من ملف «'.$fileName.'» للمؤسسة «'.$organisation['name'].'»', 0, 255));

            return [
                'count' => count($rows),
                'organisation' => $organisation['name'],
                'number' => $organisation['number'],
                'newOrganisation' => $organisation['new'],
                'newDoctors' => count($newDoctors),
            ];
        });
    }

    private function log(User $user, string $message): void
    {
        Logs::create(['type' => 'create', 'message' => $message, 'user_id' => $user->id, 'user_name' => $user->name]);
    }

    private function fail(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }
}
