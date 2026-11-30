<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Logs extends Model
{
    use HasFactory;

    protected $table = 'logs';

    protected $fillable = [
        'type',
        'message',
        'user_id',
        'user_name',
    ];

    /** عمود الرسالة 255 حرفاً: اسم طويل يُقصّ ولا يُفشل الطلب بعد أن حُفظ ما يخصه. */
    public function setMessageAttribute(?string $message): void
    {
        $this->attributes['message'] = $message === null ? null : mb_substr($message, 0, 255);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
