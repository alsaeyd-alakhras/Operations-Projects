<?php

namespace App\Services;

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

    /**
     * كل تخصيص: key, year, budget_number, date, organization_name, amount_ils (الصافي), rate_estimated,
     * ambiguous (أكثر من مؤسسة لنفس السنة ورقم الموازنة، فلا يُربط).
     *
     * @return Collection<int, array<string, mixed>>
     *
     * @throws RuntimeException
     */
    public function all(): Collection
    {
        $url = (string) config('services.allocations.url');
        $token = (string) config('services.allocations.token');
        if ($url === '' || $token === '') {
            throw new RuntimeException(self::REASON_NOT_CONFIGURED);
        }

        try {
            $response = Http::withToken($token)->acceptJson()->connectTimeout(5)->timeout(15)->get($url);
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
            ])
            ->values();
        $counts = $items->countBy('key');

        return $items->map(fn (array $item) => $item + ['ambiguous' => $counts[$item['key']] > 1]);
    }
}
