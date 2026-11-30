<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\Record;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/** ملف الإقرار (خطة 2.5). لم يُنفذ بعد. */
class RecordConsentController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** فتح الملف لمن يحق له (Record::userCanViewConsent). */
    public function show(Record $record)
    {
        abort(501);
    }

    /** رفع الملف أو استبداله (Record::userCanUploadConsent ثم replaceConsent). */
    public function store(Record $record)
    {
        abort(501);
    }
}
