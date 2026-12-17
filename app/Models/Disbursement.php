<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** دفعة صرف للأطباء: حالة واحدة أو أكثر صُرفت معاً، ويُتراجع عنها كاملة. */
class Disbursement extends Model
{
    protected $fillable = ['paid_on', 'cases_count', 'total', 'notes', 'user_id', 'user_name'];

    protected $casts = ['paid_on' => 'date', 'cases_count' => 'integer', 'total' => 'integer'];

    public function records(): HasMany
    {
        return $this->hasMany(Record::class);
    }
}
