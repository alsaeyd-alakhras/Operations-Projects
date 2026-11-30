<?php

namespace App\Imports;

use App\Models\Record;
use App\Models\Branch;
use App\Services\RecordWorkflow;
use Carbon\Carbon;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use PhpOffice\PhpSpreadsheet\Shared\Date;


class RecordsImport implements ToModel,WithHeadingRow
{
    /**
     * القيم المالية تُقبل من الملف بصلاحيتها فقط.
     * «تمت» وقرار الإدارة لا يُستوردان: كل سجل مستورد يبدأ في «جديد» (App\Services\RecordWorkflow).
     */
    public function __construct(private bool $canFinancial = false)
    {
    }

    public function formatDate($date){
        if(is_numeric($date)){
            return Carbon::createFromFormat('Y-m-d', Date::excelToDateTimeObject($date)->format('Y-m-d'));
        }else{
            return $date;
        }
    }
    /**
    * @param array $row
    *
    * @return \Illuminate\Database\Eloquent\Model|null
    */
    public function model(array $row)
    {
        // النماذج لا تحتوي كل الأعمدة (نموذج غير الماليين ينقصه عدد منها)، فالعمود الغائب فارغ
        $data = [
            'date' => $this->formatDate($row['altarykh'] ?? null),
            'name' => $row['alasm'] ?? null,
            'financier_number' => $row['mmol'] ?? null,
            'age' => $row['alaamr'] ?? null,
            'patient_ID' => $row['hoy'] ?? null,
            'phone_number1' => $row['goal1'] ?? null,
            'phone_number2' => $row['goal2'] ?? null,
            'operation' => $row['alaamly'] ?? null,
            'doctor' => $row['altbyb'] ?? null,
            'amount' => $row['altklf'] ?? null,
            'anesthesia' => $row['tbyb_altkhdyr'] ?? null,
            'notes' => $row['mlahthat'] ?? null,
            'notes_2' => $row['mlahthat_thanoy'] ?? null,
            'displacement_status' => $this->choice($row, ['hal_alnzwh_walskn_wtdrr_albyt', 'displacement_status'], Record::DISPLACEMENT_STATUSES),
            'income_status' => $this->choice($row, ['msadr_aldkhl_walwd_almaly', 'income_status'], Record::INCOME_STATUSES),
            'family_burden' => $this->choice($row, ['hjm_alasr_walhalat_alkhas', 'family_burden'], Record::FAMILY_BURDENS),
            'distributed' => $this->distributed($row),
            'branch_id' => $this->branch($row),
        ];

        if ($this->canFinancial) {
            $data += [
                'doctor_share' => $row['hs_altbyb'] ?? null,
                'anesthesiologists_share' => $row['hs_altkhdyr'] ?? null,
                'bed' => $row['almbyt'] ?? null,
                'private' => $row['khas'] ?? null,
            ];
        }

        return new Record(app(RecordWorkflow::class)->newRecordAttributes($data));
    }

    private function choice(array $row, array $headers, array $options): ?string
    {
        foreach ($headers as $header) {
            if (array_key_exists($header, $row) && $row[$header] !== null && $row[$header] !== '') {
                $value = trim($row[$header]);
                return array_key_exists($value, $options) ? $value : (array_search($value, $options, true) ?: null);
            }
        }

        return null;
    }

    private function distributed(array $row): ?bool
    {
        foreach (['tm_altwzy', 'distributed'] as $header) {
            if (array_key_exists($header, $row) && $row[$header] !== null && $row[$header] !== '') {
                return in_array($row[$header], [1, '1', true, 'نعم', 'yes'], true);
            }
        }

        return null;
    }

    private function branch(array $row): ?int
    {
        foreach (['alfraa', 'branch'] as $header) {
            if (array_key_exists($header, $row) && $row[$header] !== null && $row[$header] !== '') {
                return Branch::where('name', trim($row[$header]))->value('id');
            }
        }

        return null;
    }
}
