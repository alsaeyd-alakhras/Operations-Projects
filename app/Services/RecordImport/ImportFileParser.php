<?php

namespace App\Services\RecordImport;

use App\Exports\RecordImportTemplate;
use App\Support\ArabicText;

/** يقرأ ملف الإكسيل المرفوع إلى قيم خام لكل صف بحسب عنوان عموده (ترتيب الأعمدة لا يهم). */
class ImportFileParser
{
    public const MAX_ROWS = 2000;

    /** صف العناوين يُبحث عنه في أول الملف (قد يضيف المستخدم سطر عنوان فوقه). */
    private const HEADER_SEARCH_ROWS = 10;

    public const NO_HEADER = 'لم يُعثر على صف العناوين في الملف. نزّل النموذج وانسخ البيانات إليه.';

    public const NO_ROWS = 'لا توجد صفوف بيانات تحت صف العناوين.';

    public const TOO_MANY_ROWS = 'الملف فيه أكثر من 2000 صف. قسّمه إلى ملفات أصغر.';

    /**
     * @return array{columns: array<string, string>, ignored: list<string>, organisation_column: bool, date1904: bool, rows: array<int, array<string, mixed>>}
     *               columns: الحقل => حرف عموده في الملف
     *
     * @throws ImportException
     */
    public function parse(string $path): array
    {
        $reader = XlsxSheetReader::open($path);
        $header = null;
        $rows = [];
        $searched = 0;

        foreach ($reader->rows($this->dataSheet($reader->sheetNames())) as $number => $cells) {
            if ($header === null) {
                $header = $this->header($cells);
                if ($header === null && ++$searched >= self::HEADER_SEARCH_ROWS) {
                    break;
                }

                continue;
            }

            $row = [];
            foreach ($header['fields'] as $index => $field) {
                if (isset($cells[$index]) && ImportValues::text($cells[$index]) !== '') {
                    $row[$field] = $cells[$index];
                }
            }
            // الصف بلا أي قيمة في الأعمدة المعروفة (فارغ، أو ترقيم فقط) ليس صف بيانات
            if ($row === []) {
                continue;
            }
            if (count($rows) >= self::MAX_ROWS) {
                throw new ImportException(self::TOO_MANY_ROWS);
            }
            $rows[$number] = $row;
        }

        if ($header === null) {
            throw new ImportException(self::NO_HEADER);
        }
        if ($rows === []) {
            throw new ImportException(self::NO_ROWS);
        }

        $columns = [];
        foreach ($header['fields'] as $index => $field) {
            $columns[$field] = $this->columnLetter($index);
        }

        return [
            'columns' => $columns,
            'ignored' => $header['ignored'],
            'organisation_column' => $header['organisation'],
            'date1904' => $reader->usesDate1904(),
            'rows' => $rows,
        ];
    }

    /** ورقة «البيانات»، وإلا أول ورقة ليست «القوائم». */
    private function dataSheet(array $names): string
    {
        $find = ArabicText::normalize(RecordImportTemplate::DATA_SHEET);
        foreach ($names as $name) {
            if (ArabicText::normalize($name) === $find) {
                return $name;
            }
        }
        $lists = ArabicText::normalize(RecordImportTemplate::LISTS_SHEET);
        foreach ($names as $name) {
            if (ArabicText::normalize($name) !== $lists) {
                return $name;
            }
        }

        return $names[0];
    }

    /** صف العناوين = صف فيه عمودان معروفان على الأقل، أحدهما الاسم أو رقم الهوية (قيم البيانات قد تشبه العناوين). */
    private function header(array $cells): ?array
    {
        $fields = [];
        $ignored = [];
        $organisation = false;
        $repeated = [];
        foreach ($cells as $index => $cell) {
            $title = ImportValues::text($cell);
            if ($title === '') {
                continue;
            }
            $field = ImportColumns::fieldFor($title);
            if ($field === null) {
                if (ImportColumns::isOrganisationHeader($title)) {
                    $organisation = true;
                } else {
                    $ignored[] = mb_substr($title, 0, 60);
                }
            } elseif (in_array($field, $fields, true)) {
                $repeated[] = $field;
            } else {
                $fields[$index] = $field;
            }
        }
        if (count($fields) < 2 || array_intersect(['name', 'patient_ID'], $fields) === []) {
            return null;
        }
        if ($repeated !== []) {
            throw new ImportException('عمود مكرر في صف العناوين: '.ImportColumns::labels(array_unique($repeated)).'. احذف النسخة الزائدة.');
        }

        return ['fields' => $fields, 'ignored' => $ignored, 'organisation' => $organisation];
    }

    private function columnLetter(int $index): string
    {
        $letters = '';
        for (; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26).$letters;
        }

        return $letters;
    }
}
