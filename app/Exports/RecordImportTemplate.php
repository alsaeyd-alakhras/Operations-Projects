<?php

namespace App\Exports;

use App\Models\Branch;
use App\Models\Doctor;
use App\Services\RecordImport\ImportColumns;
use App\Services\RecordImport\ImportFileParser;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * نموذج الاستيراد المولد من النظام (خطة 2.6): ورقة «البيانات» بأعمدة ما يحق للمستخدم كتابته
 * (الإجباري أحمر بنجمة، الهوية والجوال نص)، وورقة «القوائم» من القاعدة تغذي القوائم المنسدلة.
 */
class RecordImportTemplate
{
    public const DATA_SHEET = 'البيانات';

    public const LISTS_SHEET = 'القوائم';

    private const REQUIRED_COLOR = 'FFB4232A';

    private const OPTIONAL_COLOR = 'FF4B5563';

    private const LAST_SHEET_ROW = 1048576;

    private const WIDTHS = [
        'date' => 14, 'name' => 28, 'patient_ID' => 16, 'age' => 8, 'phone_number1' => 15, 'phone_number2' => 15,
        'operation' => 24, 'doctor' => 22, 'amount' => 12, 'branch_id' => 18, 'address' => 24, 'displacement_address' => 24,
        'displacement_status' => 36, 'income_status' => 34, 'family_burden' => 24, 'anesthesia' => 18, 'doctor_share' => 13,
        'anesthesiologists_share' => 13, 'bed' => 10, 'private' => 10, 'distributed' => 12, 'notes' => 30, 'notes_2' => 30,
    ];

    private const PROMPTS = [
        'date' => 'مثال: 2025-05-01',
        'patient_ID' => '9 أرقام',
        'phone_number1' => '10 أرقام تبدأ بـ05',
        'phone_number2' => '10 أرقام تبدأ بـ05',
        'doctor' => 'اختر من القائمة أو اكتب اسم طبيب جديد',
    ];

    /** @param  list<string>  $fields  بترتيب ImportColumns::FIELDS */
    public function __construct(private readonly array $fields)
    {
    }

    public function spreadsheet(): Spreadsheet
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->getDefaultStyle()->getFont()->setName('Arial')->setSize(11);

        $data = $spreadsheet->getActiveSheet()->setTitle(self::DATA_SHEET);
        $lists = $spreadsheet->createSheet()->setTitle(self::LISTS_SHEET);
        $ranges = $this->fillLists($lists);
        $this->fillData($data, $ranges);

        $spreadsheet->setActiveSheetIndex(0);

        return $spreadsheet;
    }

    /** @return array<string, string> الحقل => مرجع قائمته */
    private function fillLists(Worksheet $sheet): array
    {
        $sheet->setRightToLeft(true);
        $lists = [
            'branch_id' => Branch::orderBy('name')->pluck('name')->all(),
            'doctor' => Doctor::orderBy('name')->pluck('name')->all(),
            'displacement_status' => array_values(ImportColumns::choices('displacement_status')),
            'income_status' => array_values(ImportColumns::choices('income_status')),
            'family_burden' => array_values(ImportColumns::choices('family_burden')),
            'distributed' => ['نعم', 'لا'],
        ];

        $ranges = [];
        $index = 0;
        foreach (array_intersect_key($lists, array_flip($this->fields)) as $field => $values) {
            $column = Coordinate::stringFromColumnIndex(++$index);
            $sheet->setCellValueExplicit($column.'1', ImportColumns::label($field), DataType::TYPE_STRING);
            foreach (array_values($values) as $row => $value) {
                // نص صريح: اسم يبدأ بـ«=» لا يصير معادلة
                $sheet->setCellValueExplicit($column.($row + 2), (string) $value, DataType::TYPE_STRING);
            }
            $sheet->getColumnDimension($column)->setWidth(self::WIDTHS[$field] + 6);
            $ranges[$field] = "'".self::LISTS_SHEET."'!\$".$column.'$2:$'.$column.'$'.max(count($values) + 1, 2);
        }
        if ($index > 0) {
            $this->styleHeader($sheet, 'A1:'.Coordinate::stringFromColumnIndex($index).'1', self::OPTIONAL_COLOR);
        }
        $sheet->freezePane('A2');
        $sheet->setSelectedCell('A2');

        return $ranges;
    }

    private function fillData(Worksheet $sheet, array $ranges): void
    {
        $sheet->setRightToLeft(true);
        $lastRow = ImportFileParser::MAX_ROWS + 1;

        foreach ($this->fields as $index => $field) {
            $column = Coordinate::stringFromColumnIndex($index + 1);
            $required = ImportColumns::isRequired($field);

            // تنسيق العمود كله دون إنشاء خلايا فارغة
            $format = match (true) {
                in_array($field, ['patient_ID', 'phone_number1', 'phone_number2'], true) => NumberFormat::FORMAT_TEXT,
                $field === 'date' => 'yyyy-mm-dd',
                default => null,
            };
            if ($format !== null) {
                $sheet->getStyle($column.'1:'.$column.self::LAST_SHEET_ROW)->getNumberFormat()->setFormatCode($format);
            }

            $sheet->setCellValueExplicit($column.'1', ImportColumns::label($field).($required ? ' *' : ''), DataType::TYPE_STRING);
            $sheet->getColumnDimension($column)->setWidth(self::WIDTHS[$field]);
            $this->styleHeader($sheet, $column.'1', $required ? self::REQUIRED_COLOR : self::OPTIONAL_COLOR);
            $this->validation($sheet, $field, $column, $lastRow, $ranges[$field] ?? null);
        }

        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->freezePane('A2');
        $sheet->setSelectedCell('A2');
    }

    private function validation(Worksheet $sheet, string $field, string $column, int $lastRow, ?string $list): void
    {
        $prompt = self::PROMPTS[$field] ?? null;
        if ($list === null && $prompt === null) {
            return;
        }

        $validation = (new DataValidation)->setAllowBlank(true);
        if ($list !== null) {
            // الطبيب يقبل اسماً جديداً؛ بقية القوائم لا تقبل غير خياراتها
            $strict = $field !== 'doctor';
            $validation->setType(DataValidation::TYPE_LIST)
                ->setFormula1($list)
                ->setShowDropDown(true)
                ->setShowErrorMessage($strict)
                ->setErrorStyle($strict ? DataValidation::STYLE_STOP : DataValidation::STYLE_INFORMATION)
                ->setErrorTitle('قيمة غير موجودة')
                ->setError('اختر قيمة من القائمة');
        }
        if ($prompt !== null) {
            $validation->setShowInputMessage(true)->setPromptTitle(ImportColumns::label($field))->setPrompt($prompt);
        }
        $validation->setSqref($column.'2:'.$column.$lastRow);
        $sheet->setDataValidation($column.'2', $validation);
    }

    private function styleHeader(Worksheet $sheet, string $range, string $color): void
    {
        $sheet->getStyle($range)->applyFromArray([
            'font' => ['bold' => true, 'color' => ['argb' => 'FFFFFFFF']],
            'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['argb' => $color]],
            'alignment' => ['horizontal' => Alignment::HORIZONTAL_CENTER, 'vertical' => Alignment::VERTICAL_CENTER, 'wrapText' => true],
            'borders' => ['allBorders' => ['borderStyle' => Border::BORDER_THIN, 'color' => ['argb' => 'FFFFFFFF']]],
        ]);
    }
}
