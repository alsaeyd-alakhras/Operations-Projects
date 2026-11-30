<?php

namespace App\Exports;

use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;

/**
 * لملفات التصدير: كل نص يبدأ بـ«=» يُكتب نصاً، فلا يصير ما أدخله مستخدم (اسم، ملاحظة) معادلة تعمل
 * عند من يفتح الملف. معادلات الملف نفسه (المجاميع) تُكتب بـ setCellValueExplicit مع TYPE_FORMULA.
 */
class TextSafeValueBinder extends DefaultValueBinder
{
    public function bindValue(Cell $cell, $value): bool
    {
        if (is_string($value) && str_starts_with($value, '=')) {
            $cell->setValueExplicit($value, DataType::TYPE_STRING);

            return true;
        }

        return parent::bindValue($cell, $value);
    }
}
