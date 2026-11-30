<?php

namespace App\Support;

/** توحيد الكتابة العربية للمقارنة والبحث (أ/ا، ة/ه، ى/ي). النص المخزن لا يتغير. */
class ArabicText
{
    private const LETTERS = ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي'];

    /** توحيد الحروف، حذف التشكيل والتطويل، وضم الفراغات المتكررة. */
    public static function normalize(?string $text): string
    {
        $text = preg_replace('/[\x{064B}-\x{065F}\x{0670}\x{0640}\x{200E}\x{200F}]/u', '', (string) $text);

        return self::squish(strtr($text, self::LETTERS));
    }

    public static function squish(?string $text): string
    {
        return trim(preg_replace('/[\s\x{00A0}]+/u', ' ', (string) $text));
    }

    /**
     * تعبير SQL يوحّد حروف عمود بنفس استبدال الحروف في normalize (دون التشكيل والفراغات).
     * $column اسم عمود مكتوب في الكود، وليس قادماً من الطلب.
     */
    public static function sqlNormalize(string $column): string
    {
        $sql = $column;
        foreach (self::LETTERS as $from => $to) {
            $sql = "REPLACE({$sql}, '{$from}', '{$to}')";
        }

        return $sql;
    }
}
