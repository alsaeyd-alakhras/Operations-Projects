<?php

namespace App\Services\RecordImport;

use App\Support\ArabicText;
use Carbon\CarbonImmutable;

/**
 * تنظيف ما يكتبه Excel والمستخدمون: أصفار محذوفة من أول الهوية والجوال، أرقام عربية،
 * تواريخ رقماً أو نصاً، فراغات ومحارف اتجاه مخفية. لا يخمّن قيمة غير مفهومة: يتركها لقواعد التحقق.
 */
final class ImportValues
{
    private const DIGITS = [
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /** محارف مخفية (اتجاه النص، فراغ بعرض صفر) تأتي مع النسخ واللصق. */
    private const INVISIBLE = '/[\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}\x{2066}-\x{2069}\x{061C}\x{FEFF}]/u';

    /** سطر واحد بلا فراغات زائدة. */
    public static function text(mixed $value): string
    {
        return ArabicText::squish(preg_replace(self::INVISIBLE, '', self::string($value)));
    }

    /** نص قد يمتد على عدة أسطر (الملاحظات). */
    public static function multiline(mixed $value): string
    {
        $text = preg_replace(self::INVISIBLE, '', str_replace(["\r\n", "\r"], "\n", self::string($value)));

        return trim(preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $text));
    }

    public static function digits(string $value): string
    {
        return strtr($value, self::DIGITS);
    }

    /** رقم الهوية. خلية رقمية فقدت صفراً أو صفرين من أولها تُكمل إلى 9 خانات (padded = true). */
    public static function patientId(mixed $value): array
    {
        $id = self::compact($value);
        $padded = (is_int($value) || is_float($value)) && preg_match('/^[0-9]{7,8}$/', $id) === 1;

        return ['value' => $padded ? str_pad($id, 9, '0', STR_PAD_LEFT) : $id, 'padded' => $padded];
    }

    /** الجوال: يعاد الصفر الذي يحذفه Excel، وتحول مقدمة 970/972 إلى 0. */
    public static function phone(mixed $value): string
    {
        $phone = preg_replace('/[()]/', '', self::compact($value));
        if (preg_match('/^(?:\+|00)?97[02]0?(5[0-9]{8})$/', $phone, $match)) {
            return '0'.$match[1];
        }

        return preg_match('/^5[0-9]{8}$/', $phone) ? '0'.$phone : $phone;
    }

    /** رقم: أرقام عربية، وفاصلة عشرية عربية، وفواصل آلاف في مواضعها الصحيحة فقط. */
    public static function number(mixed $value): string
    {
        $number = str_replace('٫', '.', self::digits(self::text($value)));

        return preg_match('/^-?\d{1,3}(?:[,٬،]\d{3})+(?:\.\d+)?$/u', $number)
            ? preg_replace('/[,٬،]/u', '', $number)
            : $number;
    }

    /**
     * التاريخ بصيغة Y-m-d، أو null إذا لم يُفهم أو كان خارج 2000 .. السنة القادمة.
     * رقم Excel التسلسلي، أو سنة-شهر-يوم، أو يوم/شهر/سنة (الترتيب العربي).
     */
    public static function date(mixed $value, bool $date1904 = false): ?string
    {
        if (is_bool($value)) {
            return null;
        }
        $text = self::digits(self::text($value));

        if (is_int($value) || is_float($value) || preg_match('/^\d{5}$/', $text)) {
            $serial = (float) (is_string($value) ? $text : $value);
            if ($serial < 1 || $serial > 100000) {
                return null;
            }
            $date = CarbonImmutable::create(1899, 12, 30)->addDays((int) floor($serial) + ($date1904 ? 1462 : 0));

            return self::reasonable($date->year, $date->month, $date->day);
        }

        $time = '(?:[ T]+\d{1,2}:\d{2}.*)?';
        if (preg_match('#^(\d{4}) ?[-/.\\\\] ?(\d{1,2}) ?[-/.\\\\] ?(\d{1,2})'.$time.'$#u', $text, $match)) {
            return self::reasonable((int) $match[1], (int) $match[2], (int) $match[3]);
        }
        if (preg_match('#^(\d{1,2}) ?[-/.\\\\] ?(\d{1,2}) ?[-/.\\\\] ?(\d{4}|\d{2})'.$time.'$#u', $text, $match)) {
            $year = (int) $match[3];

            return self::reasonable($year < 100 ? $year + 2000 : $year, (int) $match[2], (int) $match[1]);
        }

        return null;
    }

    private static function reasonable(int $year, int $month, int $day): ?string
    {
        if ($year < 2000 || $year > (int) date('Y') + 1 || ! checkdate($month, $day, $year)) {
            return null;
        }

        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /** أرقام لاتينية بلا فراغات ولا شرطات (للهوية والجوال). */
    private static function compact(mixed $value): string
    {
        return preg_replace('/[\s\x{00A0}\-\x{2010}-\x{2015}\x{0640}]/u', '', self::digits(self::text($value)));
    }

    private static function string(mixed $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_float($value) && floor($value) === $value && abs($value) < 1e15 => (string) (int) $value,
            is_scalar($value) => (string) $value,
            default => '',
        };
    }
}
