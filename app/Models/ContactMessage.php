<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** پیام فرم تماس */
#[Fillable(['name', 'email', 'subject', 'body', 'is_read'])]
class ContactMessage extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
        ];
    }
}
