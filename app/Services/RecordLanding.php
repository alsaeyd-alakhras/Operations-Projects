<?php

namespace App\Services;

use App\Models\Record;
use App\Models\User;

/** الصفحة التي تُفتح للمستخدم عند دخوله قسم السجلات (خطة 1.3). */
class RecordLanding
{
    public static function url(User $user): string
    {
        return route(Record::STAGE_ROUTES[self::stage($user)]);
    }

    /**
     * المكتب والسكرتاريا والمدير العام: «جديد».
     * من يقرر (موافقة الإدارة) أو ينفذ («تمت»): «الترشيح».
     */
    public static function stage(User $user): string
    {
        if ($user->super_admin || $user->isBranchUser()) {
            return Record::STAGE_NEW;
        }

        return $user->can('management', Record::class) || $user->can('done', Record::class)
            ? Record::STAGE_NOMINATION
            : Record::STAGE_NEW;
    }
}
