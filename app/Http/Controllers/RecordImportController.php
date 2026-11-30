<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Imports\RecordsImport;
use App\Models\Record;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

/** استيراد الإكسيل. import() هو الاستيراد الحالي إلى أن تستبدله الدوال الأخرى (خطة 2.6). */
class RecordImportController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public function import(Request $request)
    {
        $this->authorize('import', Record::class);
        $this->denyBranchUser($request);
        $file = $request->file('file');
        if (!$file) {
            return redirect()->back()->with('error', 'Please select a file to upload.');
        }
        Excel::import(new RecordsImport(
            canFinancial: $request->user()->can('financial', Record::class),
        ), $file);

        return redirect()->route('records.index')->with('success', 'تم رفع ملف الإكسيل بنجاح');
    }

    /** صفحة الاستيراد: لم تُنفذ بعد. */
    public function page()
    {
        abort(501);
    }

    /** تنزيل النموذج المولد: لم يُنفذ بعد. */
    public function template()
    {
        abort(501);
    }

    /** رفع الملف وفحص الصفوف: لم يُنفذ بعد. */
    public function preview()
    {
        abort(501);
    }

    /** تأكيد استيراد الصفوف الصحيحة: لم يُنفذ بعد. */
    public function confirm()
    {
        abort(501);
    }
}
