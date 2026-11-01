<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** لاگ صفحه‌های ۴۰۴ */
#[Fillable(['path', 'hits', 'last_seen_at'])]
class NotFoundLog extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'hits' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
