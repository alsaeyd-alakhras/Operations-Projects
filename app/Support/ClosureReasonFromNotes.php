<?php

namespace App\Support;

/** اقتراح سبب إغلاق من ملاحظات حالة أُغلقت قبل إلزام السبب. ما لا يُفهم يبقى «غير محدد». */
class ClosureReasonFromNotes
{
    /** السبب => عبارات تدل عليه (بعد توحيد الكتابة)؛ أول سبب يطابق يحسم. */
    private const PHRASES = [
        'martyr' => ['استشهد', 'شهيد', 'شهيده'],
        'death' => ['وفاه', 'متوفي', 'توفي', 'توفت'],
        'done_outside' => ['تم عمل العمليه', 'تم اجراء العمليه', 'عملت العمليه', 'عمل العمليه في'],
        'not_needed' => ['لا يحتاج', 'لا تحتاج', 'ليس بحاجه', 'ليست بحاجه'],
        'declined' => ['رفض', 'اعتذر', 'لاغي'],
        'travelled' => ['سافر', 'مسافر'],
        'unreachable' => ['لم يرد', 'لا يرد', 'جوال مغلق', 'لا يوجد رقم', 'لا يمكن الوصول', 'الرقم غير مستخدم'],
    ];

    /** «لم يتم عمل العملية» وأخواتها ليست تنفيذاً. */
    private const NOT_DONE = ['لم يتم', 'لم تتم', 'لم يعمل', 'لم تعمل', 'ما عمل'];

    public static function suggest(?string $notes): ?string
    {
        $text = self::normalize((string) $notes);
        if ($text === '') {
            return null;
        }
        foreach (self::PHRASES as $reason => $phrases) {
            if ($reason === 'done_outside' && self::contains($text, self::NOT_DONE)) {
                continue;
            }
            if (self::contains($text, $phrases)) {
                return $reason;
            }
        }

        return null;
    }

    private static function contains(string $text, array $phrases): bool
    {
        foreach ($phrases as $phrase) {
            if (str_contains($text, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private static function normalize(string $text): string
    {
        $text = str_replace(['أ', 'إ', 'آ', 'ة', 'ى', 'ـ', '_'], ['ا', 'ا', 'ا', 'ه', 'ي', '', ' '], $text);

        return trim((string) preg_replace('/\s+/u', ' ', $text));
    }
}
