<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/** گزینه نظرسنجی */
#[Fillable(['poll_id', 'title', 'sort_order', 'votes_count'])]
class PollOption extends Model
{
    use HasTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'votes_count' => 'integer',
        ];
    }

    /**
     * رابطه poll
     *
     * @return BelongsTo<Poll, $this>
     */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class);
    }

    /**
     * رابطه votes
     *
     * @return HasMany<PollVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }
}
