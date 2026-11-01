<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** خبر ذخیره‌شده توسط کاربر */
#[Fillable(['user_id', 'news_id'])]
class Bookmark extends Model
{
    /** رابطه user */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** رابطه news */
    public function news(): BelongsTo
    {
        return $this->belongsTo(News::class);
    }
}
