<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** تنظیم سایت (کلید و مقدار) */
#[Fillable(['key', 'value'])]
class Setting extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'value' => 'array',
        ];
    }
}
