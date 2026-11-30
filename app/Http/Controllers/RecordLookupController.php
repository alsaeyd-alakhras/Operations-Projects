<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/** طلبات النموذج المساعدة (خطة 1.4 و1.5 و2.3): الهوية المكررة، الأطباء، المؤسسات. لم تُنفذ بعد. */
class RecordLookupController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** السجلات السابقة بنفس رقم الهوية. */
    public function duplicate()
    {
        abort(501);
    }

    /** أسماء الأطباء لقائمة الاختيار. */
    public function doctors()
    {
        abort(501);
    }

    /** قائمة المؤسسات (الممولين) للاختيار. */
    public function organisations()
    {
        abort(501);
    }

    /** إضافة مؤسسة من النموذج. */
    public function storeOrganisation()
    {
        abort(501);
    }

    /** رقم الممول المقترح والتنبيه برقم مستخدم في سجلات بلا ممول. */
    public function checkFinancierNumber()
    {
        abort(501);
    }
}
