<?php

namespace App\Services\RecordImport;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * نتيجة رفع الملف إلى حين التأكيد: ملف خاص (storage/app/private) في مجلد صاحبه، لا يقرأه غيره،
 * ويُحذف بعد التأكيد أو الإلغاء أو انتهاء المدة. الملف المرفوع نفسه لا يُحتفظ به.
 *
 * منع التأكيد مرتين: claim تنقل الملف (عملية ذرية لا ينجح فيها إلا طلب واحد)،
 * وبعد الاستيراد يبقى أثر صغير بنتيجته حتى تنتهي المدة.
 */
class ImportPreviewStore
{
    public const TTL_MINUTES = 120;

    private const DIRECTORY = 'imports';

    private const PENDING = '.json';

    private const CLAIMED = '.claimed';

    private const DONE = '.done';

    public function put(int $userId, array $data): string
    {
        $token = Str::random(40);
        $this->disk()->put($this->path($userId, $token, self::PENDING), json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $token;
    }

    public function get(int $userId, ?string $token): ?array
    {
        return $this->read($userId, $token, self::PENDING);
    }

    /** ينجح لطلب واحد فقط. */
    public function claim(int $userId, string $token): bool
    {
        return $this->valid($token)
            && $this->disk()->exists($this->path($userId, $token, self::PENDING))
            && @$this->disk()->move($this->path($userId, $token, self::PENDING), $this->path($userId, $token, self::CLAIMED));
    }

    /** فشل الاستيراد: تعود النتيجة قابلة للتأكيد. */
    public function release(int $userId, string $token): void
    {
        $this->disk()->move($this->path($userId, $token, self::CLAIMED), $this->path($userId, $token, self::PENDING));
    }

    public function isClaimed(int $userId, ?string $token): bool
    {
        return $this->valid($token) && $this->disk()->exists($this->path($userId, $token, self::CLAIMED));
    }

    public function complete(int $userId, string $token, array $result): void
    {
        $this->disk()->put($this->path($userId, $token, self::DONE), json_encode($result, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
        $this->disk()->delete($this->path($userId, $token, self::CLAIMED));
    }

    /** نتيجة استيراد سبق تأكيده. */
    public function result(int $userId, ?string $token): ?array
    {
        return $this->read($userId, $token, self::DONE);
    }

    public function discard(int $userId, string $token): void
    {
        if ($this->valid($token)) {
            $this->disk()->delete($this->path($userId, $token, self::PENDING));
        }
    }

    /** رفع ملف جديد يلغي ما لم يُؤكد من ملفات صاحبه. */
    public function discardPending(int $userId): void
    {
        $pending = array_filter($this->disk()->files(self::DIRECTORY.'/'.$userId), fn (string $file) => str_ends_with($file, self::PENDING));
        $this->disk()->delete(array_values($pending));
    }

    /** حذف كل ما انتهت مدته، لأي مستخدم. */
    public function prune(): void
    {
        foreach ($this->disk()->allFiles(self::DIRECTORY) as $file) {
            if ($this->expired($file)) {
                $this->disk()->delete($file);
            }
        }
    }

    private function read(int $userId, ?string $token, string $suffix): ?array
    {
        if (! $this->valid($token)) {
            return null;
        }
        $path = $this->path($userId, $token, $suffix);
        if (! $this->disk()->exists($path) || $this->expired($path)) {
            return null;
        }

        return json_decode((string) $this->disk()->get($path), true);
    }

    private function expired(string $path): bool
    {
        return $this->disk()->lastModified($path) < now()->subMinutes(self::TTL_MINUTES)->getTimestamp();
    }

    private function valid(?string $token): bool
    {
        return is_string($token) && preg_match('/^[A-Za-z0-9]{40}$/', $token) === 1;
    }

    private function path(int $userId, string $token, string $suffix): string
    {
        return self::DIRECTORY.'/'.$userId.'/'.$token.$suffix;
    }

    private function disk(): Filesystem
    {
        // القرص الخاص: storage/app/private
        return Storage::disk('local');
    }
}
