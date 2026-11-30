<?php

namespace App\Services\RecordImport;

use RuntimeException;

/** خطأ في الملف كله (لا في صف): رسالته عربية وتُعرض للمستخدم كما هي. */
class ImportException extends RuntimeException
{
}
