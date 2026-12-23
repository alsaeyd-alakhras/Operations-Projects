<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use ZipArchive;

/**
 * فحص المستندات المرفوعة وتقديمها (إقرار الحالة ومرفق الممول): القرص الخاص فقط،
 * والنوع من محتوى الملف لا من اسمه ولا مما يعلنه المتصفح. $field اسم حقل الرفع ومفتاح رسالة الخطأ.
 */
class UploadedDocument
{
    public const DISK = 'local';

    public const MAX_BYTES = 25 * 1024 * 1024;

    /** الامتدادات المقبولة في اسم الملف المرفوع. */
    public const EXTENSIONS = ['pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'doc', 'docx', 'zip'];

    /** امتداد الملف المحفوظ => نوع المحتوى عند الفتح. لا يُحفظ ولا يُفتح غيرها. */
    private const CONTENT_TYPES = [
        'pdf' => 'application/pdf',
        'jpg' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'zip' => 'application/zip',
    ];

    private const IMAGES = ['jpg', 'png', 'gif', 'webp'];

    public const REASON_MISSING = 'لم يصل الملف إلى السيرفر. اختر الملف، وتأكد أن حجمه ضمن الحد المسموح.';

    public const REASON_ONE_FILE = 'يُرفع ملف واحد فقط.';

    public const REASON_TOO_LARGE = 'حجم الملف أكبر من 25 ميجابايت.';

    public const REASON_SERVER_LIMIT = 'رفض السيرفر الملف لأن حجمه أكبر من الحد المسموح في إعداداته.';

    public const REASON_INCOMPLETE = 'لم يكتمل رفع الملف على السيرفر، حاول مرة أخرى.';

    public const REASON_EMPTY = 'الملف فارغ.';

    public const REASON_TYPE = 'نوع الملف غير مسموح. المسموح: PDF أو صورة (JPG وPNG وGIF وWEBP) أو مستند Word أو ملف مضغوط (ZIP).';

    public const REASON_CONTENT = 'محتوى الملف لا يطابق امتداده أو الملف تالف.';

    public const REASON_ACTIVE_CONTENT = 'مستند Word يحتوي على ماكرو أو عناصر قابلة للتنفيذ. احفظه بصيغة PDF ثم ارفعه.';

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

    /** ملف واحد وصل كاملاً وضمن الحد. @throws ValidationException */
    public static function file(Request $request, string $field, bool $onlyThisFile = true): UploadedFile
    {
        $files = $request->allFiles();
        if (($onlyThisFile && count($files) > 1) || is_array($files[$field] ?? null)) {
            self::reject($field, self::REASON_ONE_FILE);
        }
        $file = $files[$field] ?? null;
        if (! $file) {
            self::reject($field, self::REASON_MISSING);
        }

        return self::checked($file, $field);
    }

    /** ملف وصل كاملاً وضمن الحد (يُستخدم أيضاً لعدة ملفات في طلب واحد). @throws ValidationException */
    public static function checked(UploadedFile $file, string $field): UploadedFile
    {
        if (! $file->isValid()) {
            self::reject($field, in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                ? self::REASON_SERVER_LIMIT
                : self::REASON_INCOMPLETE);
        }
        if ($file->getSize() > self::MAX_BYTES) {
            self::reject($field, self::REASON_TOO_LARGE);
        }
        if (! $file->getSize()) {
            self::reject($field, self::REASON_EMPTY);
        }

        return $file;
    }

    /**
     * الامتداد الذي يُحفظ به الملف، بعد مطابقة اسمه ومحتواه.
     *
     * @throws ValidationException
     */
    public static function verifiedExtension(UploadedFile $file, string $field): string
    {
        $claimed = Str::lower($file->getClientOriginalExtension());
        if (! in_array($claimed, self::EXTENSIONS, true)) {
            self::reject($field, self::REASON_TYPE);
        }
        $path = $file->getRealPath();
        $head = (string) file_get_contents($path, false, null, 0, 16);

        if ($claimed === 'docx') {
            self::assertPlainDocx($path, $head, $field);

            return 'docx';
        }
        if ($claimed === 'zip') {
            // ملف مضغوط يُحفظ ويُنزَّل كما هو ولا يُفتح على السيرفر أبداً
            $zip = new ZipArchive;
            if (! str_starts_with($head, "PK\x03\x04") || $zip->open($path, ZipArchive::RDONLY) !== true) {
                self::reject($field, self::REASON_CONTENT);
            }
            $zip->close();

            return 'zip';
        }
        if ($claimed === 'doc') {
            self::assertPlainDoc($path, $head, $field);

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
            self::reject($field, self::REASON_CONTENT);
        }

        return $actual;
    }

    /** docx: حزمة Word فعلية، بلا ماكرو ولا ActiveX ولا كائنات مضمنة تنفيذية. @throws ValidationException */
    private static function assertPlainDocx(string $path, string $head, string $field): void
    {
        $zip = new ZipArchive;
        if (! str_starts_with($head, "PK\x03\x04") || $zip->open($path, ZipArchive::RDONLY) !== true) {
            self::reject($field, self::REASON_CONTENT);
        }

        try {
            $types = (string) $zip->getFromName('[Content_Types].xml', 1024 * 1024);
            if ($zip->locateName('word/document.xml') === false || $types === '') {
                self::reject($field, self::REASON_CONTENT);
            }
            if (stripos($types, 'macroEnabled') !== false || stripos($types, 'vbaProject') !== false) {
                self::reject($field, self::REASON_ACTIVE_CONTENT);
            }
            if (! str_contains($types, 'wordprocessingml.document.main+xml')) {
                self::reject($field, self::REASON_CONTENT);
            }
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = Str::lower(str_replace('\\', '/', (string) $zip->getNameIndex($index)));
                if (str_contains($entry, 'vbaproject') || str_contains($entry, 'activex/')
                    || (str_contains($entry, 'embeddings/') && str_ends_with($entry, '.bin'))) {
                    self::reject($field, self::REASON_ACTIVE_CONTENT);
                }
            }
        } finally {
            $zip->close();
        }
    }

    /** doc القديم: حاوية OLE فيها مستند Word (لا برنامج تثبيت ولا غيره) وبلا مشروع VBA. @throws ValidationException */
    private static function assertPlainDoc(string $path, string $head, string $field): void
    {
        if (! str_starts_with($head, "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1")) {
            self::reject($field, self::REASON_CONTENT);
        }
        // أسماء أجزاء الحاوية مخزنة بترميز UTF-16LE
        $content = (string) file_get_contents($path);
        $has = fn (string $entry) => str_contains($content, mb_convert_encoding($entry, 'UTF-16LE', 'UTF-8'));

        if (! $has('WordDocument')) {
            self::reject($field, self::REASON_CONTENT);
        }
        if ($has('_VBA_PROJECT') || $has('Ole10Native')) {
            self::reject($field, self::REASON_ACTIVE_CONTENT);
        }
    }

    /**
     * اسم للعرض والتنزيل فقط (لا يدخل في مسار التخزين): بلا مسارات ولا محارف تحكم أو قلب اتجاه،
     * وامتداده امتداد المحتوى الفعلي.
     */
    public static function safeName(string $name, string $extension, string $fallback): string
    {
        $name = mb_scrub($name, 'UTF-8');
        $stem = (string) preg_replace('/\.[^.]*$/u', '', $name);
        $stem = (string) preg_replace('/[\p{C}\\\\\/:*?"<>|%]+/u', ' ', $stem);
        $stem = trim((string) preg_replace('/\s+/u', ' ', $stem), ' .');
        $stem = trim(mb_substr($stem, 0, 150));

        return ($stem === '' ? $fallback : $stem).'.'.$extension;
    }

    /** امتداد مسار محفوظ في $directory، أو null لأي مسار خارجه أو بغير الأنواع المسموحة. */
    public static function storedExtension(string $path, string $directory): ?string
    {
        $pattern = '#\A'.preg_quote($directory, '#').'/[A-Za-z0-9_-]+\.([a-z]+)\z#';

        return preg_match($pattern, $path, $match) && isset(self::CONTENT_TYPES[$match[1]]) ? $match[1] : null;
    }

    /**
     * على الاستضافة المشتركة جذر الموقع هو جذر المشروع وApache يقدّم أي ملف موجود مباشرة،
     * فيُمنع الوصول المباشر لمجلد الإقرارات.
     */
    public static function denyDirectWebAccess(string $directory): void
    {
        $disk = Storage::disk(self::DISK);
        $guard = $directory.'/.htaccess';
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

    /** يقدّم ملفاً محفوظاً (امتداده من storedExtension)؛ الصلاحية تُفحص قبل الاستدعاء. */
    public static function response(string $path, string $extension, string $name, string $fallbackName, string $asciiName): BinaryFileResponse
    {
        $image = in_array($extension, self::IMAGES, true);
        $inline = $image || $extension === 'pdf';

        // لا sandbox ولا default-src مع PDF: عارض المتصفح لا يعمل معهما
        $policy = match (true) {
            $extension === 'pdf' => "frame-ancestors 'self'; base-uri 'none'; form-action 'none'",
            $image => "default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'; sandbox",
            default => "default-src 'none'; frame-ancestors 'none'; sandbox",
        };

        $response = response()->file(Storage::disk(self::DISK)->path($path), [
            'Content-Type' => self::CONTENT_TYPES[$extension],
            // مستند Word لا يعرضه المتصفح فيُنزَّل
            'Content-Disposition' => HeaderUtils::makeDisposition(
                $inline ? HeaderUtils::DISPOSITION_INLINE : HeaderUtils::DISPOSITION_ATTACHMENT,
                self::safeName($name, $extension, $fallbackName),
                $asciiName.'.'.$extension,
            ),
            'Content-Security-Policy' => $policy,
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'SAMEORIGIN',
            'Referrer-Policy' => 'no-referrer',
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
        // ملف خاص: لا يُخزن في أي ذاكرة وسيطة
        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /** @throws ValidationException */
    private static function reject(string $field, string $reason): never
    {
        throw ValidationException::withMessages([$field => $reason]);
    }
}
