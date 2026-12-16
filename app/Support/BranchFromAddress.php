<?php

namespace App\Support;

/**
 * يستنتج اسم الفرع من «العنوان الحالي» المكتوب نصاً حراً.
 * «نازح من X» يعني أن X هو العنوان السابق، و«X نازح Y» يعني أنه الآن في Y.
 */
class BranchFromAddress
{
    /** اسم الفرع => الأماكن التي تدل عليه (بعد ArabicText::normalize). */
    private const PLACES = [
        'المغازي' => ['مغازي'],
        'البريج' => ['بريج'],
        'دير البلح' => ['دير البلح', 'ديرالبلح', 'دير اابلح'],
        'النصيرات' => ['نصيرات'],
        'الزوايدة' => ['زوايده'],
        'غزة' => ['غزه', 'شيخ رضوان', 'الرمال', 'تل الهوي'],
        'جباليا' => ['جباليا', 'بيت لاهيا', 'بيت حانون', 'شمال'],
        'رفح' => ['رفح'],
        'خانيونس' => ['خانيونس', 'خان يونس', 'قراره', 'مواصي'],
    ];

    /** كتابة مقطوعة لـ«دير البلح»: تُقبل فقط إن كانت هي العنوان كله. */
    private const TRUNCATED = ['دي' => 'دير البلح', 'ديد' => 'دير البلح'];

    public static function resolve(?string $address): ?string
    {
        $text = ArabicText::normalize((string) $address);
        $text = trim((string) preg_replace('/[\s\-_\/\\\\،,.()]+/u', ' ', $text));
        if ($text === '') {
            return null;
        }
        if (isset(self::TRUNCATED[$text])) {
            return self::TRUNCATED[$text];
        }

        // العنوان السابق لا يحدد الفرع
        $from = implode('|', array_map('preg_quote', array_merge(...array_values(self::PLACES))));
        $text = (string) preg_replace('/نازح(?:ه|ين)? من (?:ال)?(?:'.$from.')/u', ' ', $text);

        if (preg_match('/نازح(?:ه|ين)?(.*)$/u', $text, $matches) && $branch = self::first($matches[1])) {
            return $branch;
        }

        return self::first($text);
    }

    /** أول مكان معروف في النص. */
    private static function first(string $text): ?string
    {
        $found = null;
        $position = PHP_INT_MAX;
        foreach (self::PLACES as $branch => $places) {
            foreach ($places as $place) {
                $at = mb_strpos($text, $place);
                if ($at !== false && $at < $position) {
                    [$found, $position] = [$branch, $at];
                }
            }
        }

        return $found;
    }
}
