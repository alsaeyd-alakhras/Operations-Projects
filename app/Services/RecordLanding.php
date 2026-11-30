<?php

namespace App\Services;

use App\Models\User;

/** الصفحة التي تُفتح للمستخدم عند دخوله قسم السجلات (خطة 1.3). الرئيسية والناف يقرآنها من هنا. */
class RecordLanding
{
    /** حالياً صفحة السجلات للجميع. */
    public static function url(User $user): string
    {
        return route('records.index');
    }
}
