<?php

namespace App\Models;

use App\Enums\AdSlotType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/** جایگاه تبلیغاتی */
#[Fillable(['key', 'title', 'size', 'type', 'image', 'code', 'url', 'starts_at', 'ends_at', 'is_active'])]
class AdSlot extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'type' => AdSlotType::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }
}
