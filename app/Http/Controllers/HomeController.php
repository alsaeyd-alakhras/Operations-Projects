<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RecordColumnAccess;
use App\Models\KuwaitiCase;
use App\Models\Record;
use App\Models\User;
use App\Services\RecordLanding;
use App\Services\RecordStatistics;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\Request;
use Throwable;

class HomeController extends Controller
{
    use AuthorizesRequests, RecordColumnAccess;

    /** بيانات إحصائيات يافا (خطة 2.4). */
    public function statistics(Request $request)
    {
        abort_unless($this->canSeeStatistics($request->user()), 403);

        $filters = $request->validate([
            'year' => ['nullable', 'regex:/^(all|\d{4})$/'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from_date') ? ['after_or_equal:from_date'] : [])],
            'new_only' => ['nullable', 'boolean'],
        ], [
            'year.regex' => 'السنة غير صحيحة.',
            'from_date.date_format' => 'تاريخ البداية غير صحيح.',
            'to_date.date_format' => 'تاريخ النهاية غير صحيح.',
            'to_date.after_or_equal' => 'تاريخ النهاية قبل تاريخ البداية.',
        ]);
        if (($filters['year'] ?? null) === 'all') {
            unset($filters['year']);
        }

        return response()->json($this->recordStatistics($request->user())->build($filters));
    }

    public function index(Request $request)
    {
        $user = $request->user();
        $canYafa = $user->can('view', Record::class);
        $canKuwaiti = $user->can('view', KuwaitiCase::class);
        // صاحب «الإحصائيات» (غير الفرع) تبقى له الرئيسية ولو كان له قسم واحد
        $keepsHome = $user->can('statistics', Record::class) && ! $user->isBranchUser();

        // قسم واحد فقط: مباشرة إليه
        if (! $keepsHome && $canYafa && ! $canKuwaiti) {
            return redirect(RecordLanding::url($user));
        }
        if (! $keepsHome && $canKuwaiti && ! $canYafa) {
            return redirect()->route('kuwaiti-cases.index');
        }

        $yafaCount = null;
        $kuwaitiChip = null;

        if ($canYafa) {
            try {
                $yafaCount = Record::where('archived', 0)->count();
            } catch (Throwable $e) {
                $yafaCount = null;
            }
        }

        if ($canKuwaiti) {
            try {
                $base = KuwaitiCase::where('archived', 0);
                if ($user->isBranchUser()) {
                    $kuwaitiChip = ['label' => 'بانتظار رأي مدير المكتب', 'count' => (clone $base)->whereNull('eligible')->count()];
                } elseif ($user->can('management', KuwaitiCase::class)) {
                    $kuwaitiChip = ['label' => 'بانتظار موافقة الإدارة', 'count' => (clone $base)->where(function ($q) {
                        $q->whereNull('management_status')->orWhere('management_status', '')->orWhere('management_status', 'pending');
                    })->count()];
                } else {
                    $kuwaitiChip = ['label' => 'إجمالي الحالات', 'count' => (clone $base)->count()];
                }
            } catch (Throwable $e) {
                $kuwaitiChip = null;
            }
        }

        $statistics = null;
        if ($this->canSeeStatistics($user)) {
            $service = $this->recordStatistics($user);
            $statistics = [
                'sections' => $service->sections(),
                'years' => $service->years(),
                'includesArchive' => $service->includesArchive(),
            ];
        }

        return view('dashboard.home', compact('canYafa', 'canKuwaiti', 'yafaCount', 'kuwaitiChip', 'statistics'));
    }

    /** إحصائيات يافا: لمن يرى سجلاتها ومعه «الإحصائيات»، وليس مستخدم فرع. */
    private function canSeeStatistics(User $user): bool
    {
        return ! $user->isBranchUser()
            && $user->can('view', Record::class)
            && $user->can('statistics', Record::class);
    }

    private function recordStatistics(User $user): RecordStatistics
    {
        return new RecordStatistics($user, fn (string $column) => $this->columnAllowed($column));
    }
}
