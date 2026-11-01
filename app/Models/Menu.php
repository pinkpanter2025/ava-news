<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/** منوی سایت */
#[Fillable(['location', 'title'])]
class Menu extends Model
{
    use HasTranslations;

    /** فیلدهای دوزبانه (کلیدهای fa و en) */
    public array $translatable = ['title'];

    /** رابطه items */
    public function items(): HasMany
    {
        return $this->hasMany(MenuItem::class);
    }
}
