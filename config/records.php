<?php

return [
    /*
    | حقل «خاص» (private) في السجلات: مخفي افتراضياً من النموذج والجدول والتقارير والتصدير والاستيراد
    | والإحصائيات وملفات الأعمدة. القيم المخزنة في القاعدة لا تُمس. لإظهاره من جديد:
    | RECORDS_SHOW_PRIVATE=true في ملف .env ثم php artisan optimize:clear
    */
    'show_private' => (bool) env('RECORDS_SHOW_PRIVATE', false),
];
