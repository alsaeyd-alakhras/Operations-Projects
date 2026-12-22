<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use App\Models\User;
use App\Support\UploadedDocument;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * ملف الإقرار (خطة 2.5): ملف واحد لكل حالة على القرص الخاص، لا يُفتح إلا من هنا.
 * النوع يُحدد من محتوى الملف لا من اسمه ولا مما يعلنه المتصفح، واسم الملف المحفوظ عشوائي.
 */
class RecordConsentController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public const MAX_BYTES = UploadedDocument::MAX_BYTES;

    /** الامتدادات المقبولة في اسم الملف المرفوع. */
    public const EXTENSIONS = UploadedDocument::EXTENSIONS;

    public const REASON_ARCHIVED = 'لا يمكن رفع ملف الإقرار لحالة في الأرشيف.';

    public const REASON_FORBIDDEN = 'ليست لديك صلاحية رفع ملف الإقرار.';

    public const REASON_MISSING = UploadedDocument::REASON_MISSING;

    public const REASON_ONE_FILE = UploadedDocument::REASON_ONE_FILE;

    public const REASON_TOO_LARGE = UploadedDocument::REASON_TOO_LARGE;

    public const REASON_SERVER_LIMIT = UploadedDocument::REASON_SERVER_LIMIT;

    public const REASON_INCOMPLETE = UploadedDocument::REASON_INCOMPLETE;

    public const REASON_EMPTY = UploadedDocument::REASON_EMPTY;

    public const REASON_TYPE = UploadedDocument::REASON_TYPE;

    public const REASON_CONTENT = UploadedDocument::REASON_CONTENT;

    public const REASON_ACTIVE_CONTENT = UploadedDocument::REASON_ACTIVE_CONTENT;

    public const REASON_NOT_SAVED = 'تعذر حفظ الملف على السيرفر.';

    public const REASON_NO_FILE = 'لا يوجد ملف إقرار لهذه الحالة.';

    /** أكبر ملف يقبله السيرفر فعلاً. */
    public static function uploadLimit(): int
    {
        return UploadedDocument::uploadLimit();
    }

    /** تفاصيل ملفات الحالة للنافذة الصغيرة (لكل نوع: الاسم، من رفعه ومتى، رابط الفتح). */
    public function index(Request $request, Record $record)
    {
        abort_unless(Record::userCanViewConsent($request->user()), 403);
        $this->authorizeArchive((int) $record->archived);

        return response()->json($record->filesDetail($request->user()));
    }

    /** فتح الملف لمن يحق له (Record::userCanViewConsent) داخل المتصفح. $type: exit (الافتراضي) أو identity أو other. */
    public function show(Request $request, Record $record, string $type = 'exit')
    {
        $type = Record::fileTypeOrFail($type);
        abort_unless(Record::userCanViewConsent($request->user()), 403);
        // لا يُفتح ملف حالة مؤرشفة برقمها ممن لا يملك صفحة الأرشيف
        $this->authorizeArchive((int) $record->archived);

        $prefix = Record::FILE_TYPES[$type]['prefix'];
        $path = (string) $record->getAttribute($prefix.'_path');
        $extension = UploadedDocument::storedExtension($path, Record::CONSENT_DIRECTORY);
        abort_if($extension === null || ! Storage::disk(Record::CONSENT_DISK)->exists($path), 404, self::REASON_NO_FILE);

        return UploadedDocument::response($path, $extension, (string) $record->getAttribute($prefix.'_name'), Record::FILE_TYPES[$type]['label'], $prefix.'-'.$record->getKey());
    }

    /** رفع الملف أو استبداله (Record::userCanUploadConsent ثم replaceFile). */
    public function store(Request $request, Record $record, string $type = 'exit')
    {
        $type = Record::fileTypeOrFail($type);
        $user = $request->user();
        $this->authorizeUpload($user, $record);

        $file = UploadedDocument::file($request, 'consent');
        $extension = UploadedDocument::verifiedExtension($file, 'consent');
        $name = UploadedDocument::safeName($file->getClientOriginalName(), $extension, 'إقرار');

        $disk = Storage::disk(Record::CONSENT_DISK);
        UploadedDocument::denyDirectWebAccess(Record::CONSENT_DIRECTORY);
        $path = $file->storeAs(Record::CONSENT_DIRECTORY, Str::random(40).'.'.$extension, Record::CONSENT_DISK);
        abort_unless($path, 500, self::REASON_NOT_SAVED);

        try {
            // القفل يمنع رفعين متزامنين من ترك ملف يتيم، ويعيد فحص الأرشفة على أحدث حالة
            $record = DB::transaction(function () use ($record, $user, $path, $name, $type) {
                $locked = Record::query()->lockForUpdate()->findOrFail($record->getKey());
                $this->authorizeUpload($user, $locked);
                abort_unless($locked->replaceFile($type, $path, $name, $user->id), 500, self::REASON_NOT_SAVED);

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
            'type' => $type,
        ] + $record->consentRowData($user));
    }

    private function authorizeUpload(User $user, Record $record): void
    {
        abort_unless($user->can('view', Record::class), 403, self::REASON_FORBIDDEN);
        abort_if($record->isArchived(), 403, self::REASON_ARCHIVED);
        abort_unless($record->userCanUploadConsent($user), 403, self::REASON_FORBIDDEN);
    }
}
