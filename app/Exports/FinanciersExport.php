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
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;

/** الممولون المطابقون للفلتر الحالي، وآخر سطر مجاميعهم. */
class FinanciersExport extends TextSafeValueBinder implements FromArray, WithColumnWidths, WithCustomValueBinder, WithEvents, WithHeadings, WithTitle
{
    /**
     * @param  Collection<int, Financier>  $financiers  مع registered_cases و done_cases (و cost_total و remaining)
     * @param  bool  $showsCosts  عمودا التكاليف والمتبقي لمن يرى أموال السجلات فقط
     */
    public function __construct(protected Collection $financiers, protected bool $showsCosts = false) {}

    /**
     * أعمدة الملف بترتيبها: [العنوان، العرض، قيمة الصف، قيمة سطر المجموع، مبلغ مالي؟].
     *
     * @return list<array{0: string, 1: int, 2: callable, 3: mixed, 4?: bool}>
     */
    private function columns(): array
    {
        $amount = fn (string $key) => fn (Financier $financier) => $financier->{$key} === null ? null : (float) $financier->{$key};
        $count = fn (string $key) => fn (Financier $financier) => (int) $financier->{$key};
        $sum = fn (string $key) => (float) $this->financiers->sum($key);
        $costs = $this->showsCosts ? [
            ['التكاليف ش', 15, $amount('cost_total'), $sum('cost_total'), true],
            ['المتبقي ش', 15, $amount('remaining'), $sum('remaining'), true],
        ] : [];

        $columns = [
            ['#', 6, fn (Financier $financier, int $index) => $index + 1, null],
            ['رقم الممول', 13, fn (Financier $financier) => Financier::numberParts($financier->financier_number)['number'], null],
            ['رقم التخصيص', 14, fn (Financier $financier) => $financier->allocation_number, null],
            ['سنة التخصيص', 14, fn (Financier $financier) => $financier->allocation_year ?: Financier::numberParts($financier->financier_number)['year'], null],
            ['الاسم', 32, fn (Financier $financier) => $financier->name, 'المجموع'],
            ['المرحلة', 18, fn (Financier $financier) => $financier->stage, null],
            ['المدير', 22, fn (Financier $financier) => $financier->maneger_name, null],
            ['المبلغ ش', 15, $amount('amount_ils'), $sum('amount_ils'), true],
            ...$costs,
            ['عدد الحالات', 13, fn (Financier $financier) => $financier->number_cases === null ? null : (int) $financier->number_cases, (int) $this->financiers->sum('number_cases')],
            ['الحالات المسجلة', 16, $count('registered_cases'), (int) $this->financiers->sum('registered_cases')],
            ['الحالات المنفذة', 16, $count('done_cases'), (int) $this->financiers->sum('done_cases')],
        ];
        foreach (Financier::FLAGS as $flag => $label) {
            $columns[] = [$label, 15, fn (Financier $financier) => $financier->{$flag} ? 'نعم' : 'لا', null];
        }
        $columns[] = ['البيانات', 15, fn (Financier $financier) => $financier->isIncomplete() ? 'بيانات ناقصة' : '', null];
        $columns[] = ['النوع', 13, fn (Financier $financier) => $financier->type_label, null];

        return $columns;
    }

    public function headings(): array
    {
        return array_column($this->columns(), 0);
    }

    public function array(): array
    {
        $columns = $this->columns();
        $rows = $this->financiers->values()->map(
            fn (Financier $financier, int $index) => array_map(fn (array $column) => $column[2]($financier, $index), $columns)
        )->all();

        if ($rows !== []) {
            $rows[] = array_column($columns, 3);
        }

        return $rows;
    }

    public function title(): string
    {
        return 'الممولين';
    }

    public function columnWidths(): array
    {
        $widths = [];
        foreach ($this->columns() as $index => $column) {
            $widths[Coordinate::stringFromColumnIndex($index + 1)] = $column[1];
        }

        return $widths;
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
                    foreach ($this->columns() as $index => $column) {
                        if ($column[4] ?? false) {
                            $letter = Coordinate::stringFromColumnIndex($index + 1);
                            $sheet->getStyle("{$letter}2:{$letter}{$lastRow}")->getNumberFormat()->setFormatCode('#,##0.00;[Red]-#,##0.00');
                        }
                    }
                    $sheet->getStyle("A{$lastRow}:{$lastColumn}{$lastRow}")->applyFromArray([
                        'font' => ['bold' => true],
                        'fill' => ['fillType' => Fill::FILL_SOLID, 'startColor' => ['rgb' => 'EAF1F8']],
                    ]);
                }
            },
        ];
    }
}
