<?php

namespace App\Http\Controllers\Concerns;

use App\Models\ColumnProfile;
use App\Models\Record;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * قيود المستخدم الحالي على بيانات السجلات، مشتركة بين متحكمات السجلات.
 * يُستخدم مع AuthorizesRequests.
 */
trait RecordColumnAccess
{
    /** null = بلا قيود؛ وإلا قائمة الأعمدة المسموحة لملف الأعمدة المقيّد (انظر User::allowedRecordColumns). */
    protected function allowedColumns(): ?array
    {
        return auth()->user()?->allowedRecordColumns();
    }

    /** هل العمود (أو مفتاح الفلتر) مسموح للمستخدم الحالي؟ */
    protected function columnAllowed(string $key): bool
    {
        if (in_array($key, $this->deniedFinancialFields(), true)) {
            return false;
        }
        if (in_array($key, Record::PAGE_ALL_COLUMNS, true)) {
            return true;
        }
        $allowed = $this->allowedColumns();

        return $allowed === null || in_array(ColumnProfile::columnForFilter($key), $allowed, true);
    }

    /** الحقول المالية المحجوبة عن المستخدم الحالي (لا شيء لمن يملك records.financial). */
    protected function deniedFinancialFields(): array
    {
        return auth()->user()->can('financial', Record::class) ? [] : [...Record::FINANCIAL_FIELDS, 'paid_amount'];
    }

    /** أعمدة الجدول التي لا تُرسل قيمها للمستخدم الحالي (ملف أعمدة مقيّد أو بلا صلاحية مالية). */
    protected function hiddenColumns(): array
    {
        return array_values(array_filter(array_keys(ColumnProfile::COLUMNS), fn (string $column) => ! $this->columnAllowed($column)));
    }

    /** تفريغ قيم الأعمدة غير المسموحة من صفوف (مصفوفات) قبل التصدير أو الطباعة. */
    protected function stripRows(Collection $rows): Collection
    {
        $hidden = $this->hiddenColumns();
        if ($hidden === []) {
            return $rows;
        }
        $visible = array_values(array_diff(array_keys(ColumnProfile::COLUMNS), $hidden));

        return $rows->map(fn ($row) => ColumnProfile::stripRow((array) $row, $visible));
    }

    /** أرشيف السجلات (صفحته وفلاتره وتصديره وطباعته) يحتاج records.archive. */
    protected function authorizeArchive(int $archived): void
    {
        if ($archived !== 0) {
            $this->authorize('archive', Record::class);
        }
    }

    /** تحديد رقم ممول الحالة: صلاحية records.financier-number، مع بقاء عمود الرقم مسموحاً. */
    protected function mayAssignFinancier(): bool
    {
        return $this->columnAllowed('financier_number') && auth()->user()->can('financierNumber', Record::class);
    }

    protected function denyBranchUser(Request $request): void
    {
        abort_if($request->user()->isBranchUser(), 403);
    }
}
