<?php

namespace App\Services\RecordImport;

use DOMDocument;
use DOMElement;
use Generator;
use XMLReader;
use ZipArchive;

/**
 * قارئ xlsx للقيم فقط، صفاً صفاً: لا يبني المصنف كاملاً في الذاكرة، ويتوقف القارئ متى شاء.
 * (PhpSpreadsheet يحمّل كل خلايا الورقة قبل أن نعرف عدد صفوفها، فملف كبير يستهلك ذاكرة السيرفر.)
 * القيم: نص، أو رقم (int|float) كما خزنه Excel، أو منطقي. التاريخ رقم تسلسلي ويفسره من يعرف عموده.
 */
class XlsxSheetReader
{
    /** أقصى حجم (بعد فك الضغط) لأي جزء من الملف؛ ملف 2000 صف لا يتجاوز بضعة ميغابايت. */
    private const MAX_PART_BYTES = 20 * 1024 * 1024;

    private const MAX_COLUMNS = 100;

    private const NOT_XLSX = 'الملف ليس ملف Excel صالحاً بصيغة xlsx. احفظه بهذه الصيغة أو استخدم النموذج.';

    private const TOO_LARGE = 'الملف كبير جداً. انسخ البيانات إلى نموذج جديد وأعد رفعه.';

    /** @var array<string, string> اسم الورقة => مسارها داخل الملف */
    private array $sheets = [];

    private bool $date1904 = false;

    private function __construct(private readonly ZipArchive $zip)
    {
    }

    /** @throws ImportException */
    public static function open(string $path): self
    {
        $zip = new ZipArchive;
        if (! is_file($path) || $zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new ImportException(self::NOT_XLSX);
        }
        $reader = new self($zip);
        $reader->readWorkbook();

        return $reader;
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_map('strval', array_keys($this->sheets));
    }

    /** تقويم 1904 (بعض ملفات ماك) يزيح الأرقام التسلسلية للتواريخ. */
    public function usesDate1904(): bool
    {
        return $this->date1904;
    }

    /**
     * صفوف الورقة التي فيها قيم: رقم الصف في Excel => [رقم العمود (من 1) => القيمة].
     *
     * @return Generator<int, array<int, string|int|float|bool>>
     *
     * @throws ImportException
     */
    public function rows(string $sheet): Generator
    {
        $shared = $this->sharedStrings();
        $number = 0;

        foreach ($this->elements($this->part($this->sheets[$sheet] ?? ''), 'row') as $row) {
            $number = (int) $row->getAttribute('r') ?: $number + 1;
            $column = 0;
            $values = [];
            foreach ($this->children($row, 'c') as $cell) {
                $column = $this->columnIndex($cell->getAttribute('r')) ?: $column + 1;
                if ($column > self::MAX_COLUMNS) {
                    continue;
                }
                $value = $this->value($cell, $shared);
                if ($value !== null && $value !== '') {
                    $values[$column] = $value;
                }
            }
            if ($values !== []) {
                yield $number => $values;
            }
        }
    }

    private function readWorkbook(): void
    {
        $targets = [];
        foreach ($this->elements($this->part('xl/_rels/workbook.xml.rels'), 'Relationship') as $relation) {
            $target = $relation->getAttribute('Target');
            $targets[$relation->getAttribute('Id')] = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
        }

        $workbook = $this->part('xl/workbook.xml');
        foreach ($this->elements($workbook, 'workbookPr') as $properties) {
            $this->date1904 = in_array($properties->getAttribute('date1904'), ['1', 'true'], true);
        }
        foreach ($this->elements($workbook, 'sheet') as $sheet) {
            $id = '';
            foreach ($sheet->attributes as $attribute) {
                if ($attribute->localName === 'id') {
                    $id = $attribute->value;
                }
            }
            if (isset($targets[$id])) {
                $this->sheets[$sheet->getAttribute('name')] = $targets[$id];
            }
        }
        if ($this->sheets === []) {
            throw new ImportException(self::NOT_XLSX);
        }
    }

    private function sharedStrings(): array
    {
        if ($this->zip->locateName('xl/sharedStrings.xml') === false) {
            return [];
        }
        $strings = [];
        foreach ($this->elements($this->part('xl/sharedStrings.xml'), 'si') as $item) {
            $strings[] = $this->text($item);
        }

        return $strings;
    }

    private function part(string $name): string
    {
        $stat = $name === '' ? false : $this->zip->statName($name);
        if ($stat === false) {
            throw new ImportException(self::NOT_XLSX);
        }
        if ($stat['size'] > self::MAX_PART_BYTES) {
            throw new ImportException(self::TOO_LARGE);
        }
        $xml = $this->zip->getFromName($name, self::MAX_PART_BYTES);
        // لا DTD ولا ترميز غير UTF-8 (ملفات Excel لا تحتاجهما، وهما باب لهجمات XML)
        if ($xml === false || $xml === '' || str_contains($xml, "\0") || stripos($xml, '<!DOCTYPE') !== false) {
            throw new ImportException(self::NOT_XLSX);
        }

        return $xml;
    }

    /** عناصر XML باسمها المحلي (مهما كانت البادئة)، واحداً واحداً. */
    private function elements(string $xml, string $name): Generator
    {
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $reader = new XMLReader;
        try {
            if (! $reader->XML($xml, null, LIBXML_NONET | LIBXML_COMPACT)) {
                throw new ImportException(self::NOT_XLSX);
            }
            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === $name) {
                    $node = $reader->expand(new DOMDocument);
                    if ($node instanceof DOMElement) {
                        yield $node;
                    }
                }
            }
            if (libxml_get_last_error() && libxml_get_last_error()->level === LIBXML_ERR_FATAL) {
                throw new ImportException(self::NOT_XLSX);
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /** @return iterable<DOMElement> */
    private function children(DOMElement $element, string $name): iterable
    {
        foreach ($element->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $name) {
                yield $child;
            }
        }
    }

    /** نص خلية أو نص مشترك: كل مقاطع t عدا النطق الصوتي (rPh). */
    private function text(DOMElement $element): string
    {
        $text = '';
        foreach ($element->childNodes as $child) {
            if (! $child instanceof DOMElement || $child->localName === 'rPh') {
                continue;
            }
            $text .= $child->localName === 't' ? $child->textContent : $this->text($child);
        }

        // Excel يكتب محارف التحكم بصيغة _x000D_
        return preg_replace_callback('/_x([0-9A-Fa-f]{4})_/', fn (array $match) => (string) mb_chr(hexdec($match[1]), 'UTF-8'), $text);
    }

    private function value(DOMElement $cell, array $shared): string|int|float|bool|null
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            foreach ($this->children($cell, 'is') as $inline) {
                return $this->text($inline);
            }

            return null;
        }

        $raw = null;
        foreach ($this->children($cell, 'v') as $child) {
            $raw = $child->textContent;
        }
        if ($raw === null || $raw === '') {
            return null;
        }

        return match ($type) {
            's' => $shared[(int) $raw] ?? null,
            'b' => $raw === '1',
            '', 'n' => $this->number($raw),
            default => $raw,
        };
    }

    private function number(string $raw): string|int|float
    {
        if (! is_numeric($raw)) {
            return $raw;
        }
        $number = (float) $raw;

        return floor($number) === $number && abs($number) < 1e15 ? (int) $number : $number;
    }

    /** "AB12" => 28 */
    private function columnIndex(string $reference): int
    {
        if (! preg_match('/^([A-Z]{1,3})\d*$/', $reference, $match)) {
            return 0;
        }
        $index = 0;
        foreach (str_split($match[1]) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index;
    }
}
