<?php

namespace App\Models;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** کار هوش مصنوعی (بازنویسی، ترجمه، سئو) */
#[Fillable(['rss_item_id', 'news_id', 'type', 'status', 'cost', 'tokens_in', 'tokens_out', 'error'])]
class AiJob extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'type' => AiJobType::class,
            'status' => AiJobStatus::class,
            'cost' => 'decimal:6',
            'tokens_in' => 'integer',
            'tokens_out' => 'integer',
        ];
    }

    /**
     * رابطه rssItem
     *
     * @return BelongsTo<RssItem, $this>
     */
    public function rssItem(): BelongsTo
    {
        return $this->belongsTo(RssItem::class);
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
