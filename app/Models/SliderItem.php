<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** آیتم اسلایدر صفحه اصلی */
#[Fillable(['news_id', 'sort_order', 'active_until'])]
class SliderItem extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'active_until' => 'datetime',
        ];
    }

    /**
     * رابطه news
     *
     * @return BelongsTo<News, $this>
     */
    public function news(): BelongsTo
    {
        return $this->belongsTo(News::class);
    }
}
