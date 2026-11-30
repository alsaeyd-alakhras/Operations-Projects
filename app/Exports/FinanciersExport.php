<?php

namespace App\Exports;

use App\Models\Financier;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithColumnWidths;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithTitle;
use Maatwebsite\Excel\Events\AfterSheet;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/** الممولون المطابقون للفلتر الحالي، وآخر سطر مجاميعهم. */
class FinanciersExport extends DefaultValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithTitle
{
    /** @param  Collection<int, Financier>  $financiers  مع registered_cases و done_cases */
    public function __construct(protected Collection $financiers) {}

    public function headings(): array
    {
        return array_merge(
            ['#', 'رقم الممول', 'الاسم', 'المرحلة', 'المدير', 'المبلغ ش', 'عدد الحالات', 'الحالات المسجلة', 'الحالات المنفذة'],
            array_values(Financier::FLAGS),
            ['البيانات']
        );
    }

    public function array(): array
    {
        $rows = $this->financiers->values()->map(function (Financier $financier, int $index) {
            $row = [
                $index + 1,
                $financier->financier_number,
                $financier->name,
                $financier->stage,
                $financier->maneger_name,
                is_null($financier->amount_ils) ? null : (float) $financier->amount_ils,
                is_null($financier->number_cases) ? null : (int) $financier->number_cases,
                (int) $financier->registered_cases,
                (int) $financier->done_cases,
            ];
            foreach (array_keys(Financier::FLAGS) as $flag) {
                $row[] = $financier->{$flag} ? 'نعم' : 'لا';
            }
            $row[] = $financier->isIncomplete() ? 'بيانات ناقصة' : '';

            return $row;
        })->all();

        if ($rows !== []) {
            $rows[] = [
                null, null, 'المجموع', null, null,
                (float) $this->financiers->sum('amount_ils'),
                (int) $this->financiers->sum('number_cases'),
                (int) $this->financiers->sum('registered_cases'),
                (int) $this->financiers->sum('done_cases'),
            ];
        }

        return $rows;
    }

    /** نص يبدأ بـ= يبقى نصاً ولا يُنفذ كمعادلة. */
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }

    public function title(): string
    {
        return 'الممولين';
    }

    public function columnWidths(): array
    {
        return ['A' => 6, 'B' => 13, 'C' => 32, 'D' => 18, 'E' => 22, 'F' => 15, 'G' => 13, 'H' => 16, 'I' => 16, 'J' => 15, 'K' => 15, 'L' => 15, 'M' => 15, 'N' => 15];
    }

    public function registerEvents(): array
    {
        return [
            AfterSheet::class => function (AfterSheet $event) {
                $sheet = $event->sheet->getDelegate();
                $lastColumn = Coordinate::stringFromColumnIndex(count($this->headings()));
                $count = $this->financiers->count();
                $lastDataRow = $count + 1;
                $lastRow = $count > 0 ? $count + 2 : 1;

                $sheet->setRightToLeft(true);
                $sheet->getParent()->getDefaultStyle()->getFont()->setName('Arial')->setSize(11);
                $sheet->getStyle("A1:{$lastColumn}1")->applyFromArray([
                    'font' => ['bold' => true, 'color' => ['rgb' => 'FFFFFF']],
                    'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => '1F4E78']],
                ]);
                $sheet->getRowDimension(1)->setRowHeight(24);
                $sheet->freezePane('A2');
                $sheet->setAutoFilter("A1:{$lastColumn}{$lastDataRow}");
                $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getAlignment()
                    ->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER);
                $sheet->getStyle("A1:{$lastColumn}{$lastRow}")->getBorders()->getAllBorders()
                    ->setBorderStyle(Border::BORDER_THIN)->getColor()->setRGB('BFBFBF');

                if ($count > 0) {
                    $sheet->getStyle("F2:F{$lastRow}")->getNumberFormat()->setFormatCode('#,##0.00');
                    $sheet->getStyle("A{$lastRow}:{$lastColumn}{$lastRow}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF1F8']],
                    ]);
                }
            },
        ];
    }
}
