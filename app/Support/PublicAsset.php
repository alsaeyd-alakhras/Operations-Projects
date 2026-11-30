<?php

namespace App\Support;

/**
 * رابط ملف من public/ مع رقم نسخة من وقت تعديله. المتصفح يحتفظ بملفات JS وCSS ساعة (‎.htaccess)،
 * فبدونه قد تعمل صفحة جديدة بسكربت قديم بعد الرفع.
 */
final class PublicAsset
{
    public static function url(string $path): string
    {
        $file = public_path($path);

        return asset($path).(is_file($file) ? '?v='.filemtime($file) : '');
    }
}
