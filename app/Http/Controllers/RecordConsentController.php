<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Models\User;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Throwable;
use ZipArchive;

/**
 * ملف الإقرار (خطة 2.5): ملف واحد لكل حالة على القرص الخاص، لا يُفتح إلا من هنا.
 * النوع يُحدد من محتوى الملف لا من اسمه ولا مما يعلنه المتصفح، واسم الملف المحفوظ عشوائي.
 */
class RecordConsentController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public const MAX_BYTES = 25 * 1024 * 1024;

    /** الامتدادات المقبولة في اسم الملف المرفوع. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx'];

    /** امتداد الملف المحفوظ => نوع المحتوى عند الفتح. لا يُحفظ ولا يُفتح غيرها. */
    private const CONTENT_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    ];

    private const IMAGES = ['jpg', 'png', 'gif', 'webp'];

    public const REASON_ARCHIVED = 'لا يمكن رفع ملف الإقرار لحالة في الأرشيف.';

    public const REASON_FORBIDDEN = 'ليست لديك صلاحية رفع ملف الإقرار.';

    public const REASON_MISSING = 'لم يصل الملف إلى السيرفر. اختر الملف، وتأكد أن حجمه ضمن الحد المسموح.';

    public const REASON_ONE_FILE = 'يُرفع ملف واحد فقط.';

    public const REASON_TOO_LARGE = 'حجم الملف أكبر من 25 ميجابايت.';

    public const REASON_SERVER_LIMIT = 'رفض السيرفر الملف لأن حجمه أكبر من الحد المسموح في إعداداته.';

    public const REASON_INCOMPLETE = 'لم يكتمل رفع الملف على السيرفر، حاول مرة أخرى.';

    public const REASON_EMPTY = 'الملف فارغ.';

    public const REASON_TYPE = 'نوع الملف غير مسموح. المسموح: PDF أو صورة (JPG وPNG وGIF وWEBP) أو مستند Word.';

    public const REASON_CONTENT = 'محتوى الملف لا يطابق امتداده أو الملف تالف.';

    public const REASON_ACTIVE_CONTENT = 'مستند Word يحتوي على ماكرو أو عناصر قابلة للتنفيذ. احفظه بصيغة PDF ثم ارفعه.';

    public const REASON_NOT_SAVED = 'تعذر حفظ الملف على السيرفر.';

    public const REASON_NO_FILE = 'لا يوجد ملف إقرار لهذه الحالة.';

    /** أكبر ملف يقبله السيرفر فعلاً: حد النظام أو حدود PHP الحالية، أيها أصغر. */
    public static function uploadLimit(): int
    {
        $limits = [self::MAX_BYTES];
        $file = ini_parse_quantity((string) ini_get('upload_max_filesize'));
        if ($file > 0) {
            $limits[] = $file;
        }
        $post = ini_parse_quantity((string) ini_get('post_max_size'));
        if ($post > 0) {
            // الطلب أكبر من الملف نفسه قليلاً (ترويسات multipart)
            $limits[] = max(0, $post - 64 * 1024);
        }

        return min($limits);
    }

    /** فتح الملف لمن يحق له (Record::userCanViewConsent). */
    public function show(Request $request, Record $record)
    {
        abort_unless(Record::userCanViewConsent($request->user()), 403);
        // لا يُفتح ملف حالة مؤرشفة برقمها ممن لا يملك صفحة الأرشيف
        $this->authorizeArchive((int) $record->archived);

        $path = (string) $record->consent_path;
        $extension = $this->storedExtension($path);
        $disk = Storage::disk(Record::CONSENT_DISK);
        abort_if($extension === null || ! $disk->exists($path), 404, self::REASON_NO_FILE);

        $image = in_array($extension, self::IMAGES, true);
        $inline = $image || $extension === 'pdf';

        // لا sandbox ولا default-src مع PDF: عارض المتصفح لا يعمل معهما
        $policy = match (true) {
            $extension === 'pdf' => "frame-ancestors 'self'; base-uri 'none'; form-action 'none'",
            $image => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox",
            default => "default-src 'none'; frame-ancestors 'none'; sandbox",
        };

        $response = response()->file($disk->path($path), [
            'Content-Type' => self::CONTENT_TYPES[$extension],
            // مستند Word لا يعرضه المتصفح فيُنزَّل
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                $this->safeName((string) $record->consent_name, $extension),
                'consent-'.$record->getKey().'.'.$extension,
            ),
            'Content-Security-Policy' => $policy,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
        // بيانات مريض: لا تُخزن في أي ذاكرة وسيطة
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /** رفع الملف أو استبداله (Record::userCanUploadConsent ثم replaceConsent). */
    public function store(Request $request, Record $record)
    {
        $user = $request->user();
        $this->authorizeUpload($user, $record);

        $file = $this->uploadedFile($request);
        $extension = $this->verifiedExtension($file);
        $name = $this->safeName($file->getClientOriginalName(), $extension);

        $disk = Storage::disk(Record::CONSENT_DISK);
        $this->denyDirectWebAccess();
        $path = $file->storeAs(Record::CONSENT_DIRECTORY, Str::random(40).'.'.$extension, Record::CONSENT_DISK);
        abort_unless($path, 500, self::REASON_NOT_SAVED);

        try {
            // القفل يمنع رفعين متزامنين من ترك ملف يتيم، ويعيد فحص الأرشفة على أحدث حالة
            $record = DB::transaction(function () use ($record, $user, $path, $name) {
                $locked = Record::query()->lockForUpdate()->findOrFail($record->getKey());
                $this->authorizeUpload($user, $locked);
                abort_unless($locked->replaceConsent($path, $name, $user->id), 500, self::REASON_NOT_SAVED);

                return $locked;
            });
        } catch (Throwable $exception) {
            $disk->delete($path);

            throw $exception;
        }

        $canView = Record::userCanViewConsent($user);

        return response()->json([
            'message' => 'تم رفع ملف الإقرار',
            'record_id' => $record->getKey(),
            'consent_name' => $canView ? $record->consent_name : null,
        ] + $record->consentRowData($user));
    }

    private function authorizeUpload(User $user, Record $record): void
    {
        abort_unless($user->can('view', Record::class), 403, self::REASON_FORBIDDEN);
        abort_if($record->isArchived(), 403, self::REASON_ARCHIVED);
        abort_unless($record->userCanUploadConsent($user), 403, self::REASON_FORBIDDEN);
    }

    /** ملف واحد وصل كاملاً وضمن الحد. @throws ValidationException */
    private function uploadedFile(Request $request): UploadedFile
    {
        $files = $request->allFiles();
        if (count($files) > 1 || is_array($files['consent'] ?? null)) {
            $this->reject(self::REASON_ONE_FILE);
        }
        $file = $files['consent'] ?? null;
        if (! $file) {
            $this->reject(self::REASON_MISSING);
        }
        if (! $file->isValid()) {
            $this->reject(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? self::REASON_SERVER_LIMIT
                : self::REASON_INCOMPLETE);
        }
        if ($file->getSize() > self::MAX_BYTES) {
            $this->reject(self::REASON_TOO_LARGE);
        }
        if (! $file->getSize()) {
            $this->reject(self::REASON_EMPTY);
        }

        return $file;
    }

    /**
     * الامتداد الذي يُحفظ به الملف، بعد مطابقة اسمه ومحتواه.
     *
     * @throws ValidationException
     */
    private function verifiedExtension(UploadedFile $file): string
    {
        $claimed = Str::lower($file->getClientOriginalExtension());
        if (! in_array($claimed, self::EXTENSIONS, true)) {
            $this->reject(self::REASON_TYPE);
        }
        $path = $file->getRealPath();
        $head = (string) file_get_contents($path, false, null, 0, 16);

        if ($claimed === 'docx') {
            $this->assertPlainDocx($path, $head);

            return 'docx';
        }
        if ($claimed === 'doc') {
            $this->assertPlainDoc($path, $head);

            return 'doc';
        }

        $actual = match (true) {
            str_starts_with($head, '%PDF-') => 'pdf',
            str_starts_with($head, "\xFF\xD8\xFF") => 'jpg',
            str_starts_with($head, "\x89PNG\r\n\x1A\n") => 'png',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'webp',
            default => null,
        };
        // صورة بامتداد صورة أخرى تُقبل وتُحفظ بامتداد محتواها؛ PDF لا يتبادل مع غيره
        if ($actual === null
            || ($actual === 'pdf') !== ($claimed === 'pdf')
            || $file->getMimeType() !== self::CONTENT_TYPES[$actual]
            || ($actual !== 'pdf' && @getimagesize($path) === false)) {
            $this->reject(self::REASON_CONTENT);
        }

        return $actual;
    }

    /** docx: حزمة Word فعلية، بلا ماكرو ولا ActiveX ولا كائنات مضمنة تنفيذية. @throws ValidationException */
    private function assertPlainDocx(string $path, string $head): void
    {
        $zip = new ZipArchive;
        if (! str_starts_with($head, "PK\x03\x04") || $zip->open($path, ZipArchive::RDONLY) !== true) {
            $this->reject(self::REASON_CONTENT);
        }

        try {
            $types = (string) $zip->getFromName('[Content_Types].xml', 1024 * 1024);
            if ($zip->locateName('word/document.xml') === false || $types === '') {
                $this->reject(self::REASON_CONTENT);
            }
            if (stripos($types, 'macroEnabled') !== false || stripos($types, 'vbaProject') !== false) {
                $this->reject(self::REASON_ACTIVE_CONTENT);
            }
            if (! str_contains($types, 'wordprocessingml.document.main+xml')) {
                $this->reject(self::REASON_CONTENT);
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = Str::lower(str_replace('\\', '/', (string) $zip->getNameIndex($index)));
                if (str_contains($entry, 'vbaproject') || str_contains($entry, 'activex/')
                    || (str_contains($entry, 'embeddings/') && str_ends_with($entry, '.bin'))) {
                    $this->reject(self::REASON_ACTIVE_CONTENT);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** doc القديم: حاوية OLE فيها مستند Word (لا برنامج تثبيت ولا غيره) وبلا مشروع VBA. @throws ValidationException */
    private function assertPlainDoc(string $path, string $head): void
    {
        if (! str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            $this->reject(self::REASON_CONTENT);
        }
        // أسماء أجزاء الحاوية مخزنة بترميز UTF-16LE
        $content = (string) file_get_contents($path);
        $has = fn (string $entry) => str_contains($content, mb_convert_encoding($entry, 'UTF-16LE', 'UTF-8'));

        if (! $has('WordDocument')) {
            $this->reject(self::REASON_CONTENT);
        }
        if ($has('_VBA_PROJECT') || $has('Ole10Native')) {
            $this->reject(self::REASON_ACTIVE_CONTENT);
        }
    }

    /**
     * اسم للعرض والتنزيل فقط (لا يدخل في مسار التخزين): بلا مسارات ولا محارف تحكم أو قلب اتجاه،
     * وامتداده امتداد المحتوى الفعلي.
     */
    private function safeName(string $name, string $extension): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $stem = (string) preg_replace('/\.[^.]*$/u', '', $name);
        $stem = (string) preg_replace('/[\p{C}\\\\\/:*?"<>|%]+/u', ' ', $stem);
        $stem = trim((string) preg_replace('/\s+/u', ' ', $stem), ' .');
        $stem = trim(mb_substr($stem, 0, 150));

        return ($stem === '' ? 'إقرار' : $stem).'.'.$extension;
    }

    /** امتداد مسار محفوظ من هنا، أو null لأي مسار خارج مجلد الإقرارات أو بغير أنواعه. */
    private function storedExtension(string $path): ?string
    {
        $pattern = '#\A'.preg_quote(Record::CONSENT_DIRECTORY, '#').'/[A-Za-z0-9_-]+\.([a-z]+)\z#';

        return preg_match($pattern, $path, $match) && isset(self::CONTENT_TYPES[$match[1]]) ? $match[1] : null;
    }

    /**
     * على الاستضافة المشتركة جذر الموقع هو جذر المشروع وApache يقدّم أي ملف موجود مباشرة،
     * فيُمنع الوصول المباشر لمجلد الإقرارات.
     */
    private function denyDirectWebAccess(): void
    {
        $disk = Storage::disk(Record::CONSENT_DISK);
        $guard = Record::CONSENT_DIRECTORY.'/.htaccess';
        if (! $disk->exists($guard)) {
            $disk->put($guard, implode("\n", [
                '<IfModule mod_authz_core.c>',
                '    Require all denied',
                '</IfModule>',
                '<IfModule !mod_authz_core.c>',
                '    Order allow,deny',
                '    Deny from all',
                '</IfModule>',
                '',
            ]));
        }
    }

    /** @throws ValidationException */
    private function reject(string $reason): never
    {
        throw ValidationException::withMessages(['consent' => $reason]);
    }
}
