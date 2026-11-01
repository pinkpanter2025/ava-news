<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Spatie\Translatable\HasTranslations;

/** دسته‌بندی خبر (درختی و دوزبانه) */
#[Fillable(['name', 'slug', 'parent_id', 'is_active', 'sort_order'])]
class Category extends Model
{
    use HasTranslations, SoftDeletes;

    /** فیلدهای دوزبانه (کلیدهای fa و en) */
    public array $translatable = ['name', 'slug'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /** رابطه parent */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    /** رابطه children */
    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    /** رابطه news */
    public function news(): HasMany
    {
        return $this->hasMany(News::class);
    }
}
