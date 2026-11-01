<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** ویژگی قابل روشن و خاموش سایت */
#[Fillable(['key', 'title', 'is_enabled'])]
class Feature extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
        ];
    }
}
