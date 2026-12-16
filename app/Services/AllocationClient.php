<?php

namespace App\Services;

use App\Support\ArabicText;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * قراءة تخصيصات قسم الصحة من برنامج التخصيصات (config services.allocations).
 * الطلب من السيرفر فقط، فلا يصل الرمز إلى المتصفح. رسالة الاستثناء عربية وتُعرض للمستخدم.
 */
class AllocationClient
{
    public const REASON_NOT_CONFIGURED = 'لم يُضبط رابط برنامج التخصيصات على السيرفر (ALLOCATIONS_API_URL و ALLOCATIONS_API_TOKEN).';

    public const REASON_UNAVAILABLE = 'تعذر الاتصال ببرنامج التخصيصات، حاول لاحقاً.';

    /** أقصى عدد تعرضه قائمة الاختيار. */
    public const LIMIT = 100;

    /**
     * أحدث التخصيصات المطابقة (اسم المؤسسة أو رقم الموازنة)، حتى LIMIT.
     * نسخة البرنامج التي لا تفهم q و limit تعيد كل التخصيصات بلا meta، فتُصفّى وتُقتطع هنا.
     *
     * @return array{items: Collection<int, array<string, mixed>>, truncated: bool}
     *
     * @throws RuntimeException
     */
    public function search(string $term = ''): array
    {
        $term = trim($term);
        [$items, $meta] = $this->fetch(['limit' => self::LIMIT] + ($term === '' ? [] : ['q' => $term]));

        if ($meta === null && $term !== '') {
            $needle = $this->normalize($term);
            $items = $items->filter(fn (array $item) => str_contains($this->normalize($item['organization_name']), $needle)
                || str_contains((string) $item['budget_number'], $needle));
        }
        $truncated = $meta === null ? $items->count() > self::LIMIT : ! empty($meta['truncated']);

        return [
            'items' => $items->sortBy([['date', 'desc'], ['budget_number', 'desc']])->take(self::LIMIT)->values(),
            'truncated' => $truncated,
        ];
    }

    /**
     * تخصيص بعينه (السنة ورقم الموازنة): أكثر من عنصر يعني أكثر من مؤسسة لنفس الرقم.
     * يُصفّى هنا أيضاً لأن النسخة القديمة من البرنامج لا تفهم budget_number.
     *
     * @return Collection<int, array<string, mixed>>
     *
     * @throws RuntimeException
     */
    public function find(int $year, int $budgetNumber): Collection
    {
        [$items] = $this->fetch(['year' => $year, 'budget_number' => $budgetNumber]);

        return $items->where('key', $year.'-'.$budgetNumber)->values();
    }

    private function normalize(string $text): string
    {
        $digits = array_combine(['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'], range(0, 9));

        return strtr(mb_strtolower(ArabicText::normalize($text)), $digits);
    }

    /**
     * كل تخصيص: key, year, budget_number, date, organization_name, amount_ils (الصافي), rate_estimated,
     * ambiguous (أكثر من مؤسسة لنفس السنة ورقم الموازنة، فلا يُربط).
     *
     * @return array{0: Collection<int, array<string, mixed>>, 1: array<string, mixed>|null} العناصر و meta الرد
     *
     * @throws RuntimeException
     */
    private function fetch(array $query): array
    {
        $url = (string) config('services.allocations.url');
        $token = (string) config('services.allocations.token');
        if ($url === '' || $token === '') {
            throw new RuntimeException(self::REASON_NOT_CONFIGURED);
        }

        try {
            $response = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(15)->get($url, $query);
        } catch (Throwable $exception) {
            report($exception);

            throw new RuntimeException(self::REASON_UNAVAILABLE);
        }
        $data = $response->successful() ? $response->json('data') : null;
        if (! is_array($data)) {
            report(new RuntimeException('Allocations API answered with status '.$response->status()));

            throw new RuntimeException(self::REASON_UNAVAILABLE);
        }

        $items = collect($data)
            ->filter(fn ($item) => is_array($item)
                && (int) ($item['year'] ?? 0) >= 2000
                && (int) ($item['budget_number'] ?? 0) > 0
                && is_string($item['organization_name'] ?? null) && trim($item['organization_name']) !== ''
                && is_numeric($item['amount_ils'] ?? null))
            ->map(fn (array $item) => [
                'key' => (int) $item['year'].'-'.(int) $item['budget_number'],
                'year' => (int) $item['year'],
                'budget_number' => (int) $item['budget_number'],
                'date' => (string) ($item['date'] ?? ''),
                'organization_name' => mb_substr(trim($item['organization_name']), 0, 255),
                'amount_ils' => round((float) $item['amount_ils'], 2),
                'rate_estimated' => (bool) ($item['rate_estimated'] ?? false),
                // البرنامج يحسبها على كل التخصيصات قبل البحث والاقتطاع
                'ambiguous' => (bool) ($item['ambiguous'] ?? false),
            ])
            ->values();
        $counts = $items->countBy('key');

        $items = $items->map(fn (array $item) => ['ambiguous' => $item['ambiguous'] || $counts[$item['key']] > 1] + $item);
        $meta = $response->json('meta');

        return [$items, is_array($meta) ? $meta : null];
    }
}
