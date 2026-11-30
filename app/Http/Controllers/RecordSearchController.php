<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;

/** نتائج البحث في الصفحات الأخرى (خطة 2.2). لم يُنفذ بعد. */
class RecordSearchController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    public function index()
    {
        abort(501);
    }
}
