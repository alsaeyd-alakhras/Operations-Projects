<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** إشعار صرف أو كشف تحويل مرفوع على ممول (اختياري، أكثر من ملف). */
class FinancierNotice extends Model
{
    public const DIRECTORY = 'financier-notices';

    protected $fillable = ['financier_id', 'path', 'name', 'uploaded_by', 'uploaded_by_name'];

    /** مسار الملف لا يخرج للواجهة؛ يُفتح من route يفحص الصلاحية. */
    protected $hidden = ['path'];

    public function financier(): BelongsTo
    {
        return $this->belongsTo(Financier::class);
    }
}
