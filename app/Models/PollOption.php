<?php

namespace App\Models;

use App\Models\Concerns\SanitizesTranslations;
use App\Observers\PollOptionObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * گزینه نظرسنجی
 *
 * @property int $id
 * @property int $poll_id
 * @property int $sort_order
 * @property int $votes_count
 */
#[Fillable(['poll_id', 'title', 'sort_order', 'votes_count'])]
#[ObservedBy(PollOptionObserver::class)]
class PollOption extends Model
{
    use SanitizesTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['title'];

    /** عنوان گزینه متن ساده است */
    protected function htmlTranslatableFields(): array
    {
        return [];
    }

    protected function plainTextTranslatableFields(): array
    {
        return ['title'];
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'votes_count' => 'integer',
        ];
    }

    /**
     * آیا این گزینه رأی دارد؟ هم شمارنده و هم خود رأی‌ها بررسی می‌شوند
     * (شمارنده کش است و ممکن است عقب بماند؛ رأی ثبت‌شده منبع حقیقت است).
     */
    public function hasVotes(): bool
    {
        return $this->votes_count > 0 || $this->votes()->exists();
    }

    /** دلیل ممنوع بودن حذف گزینه، یا null اگر مجاز است */
    public function deletionBlockReason(): ?string
    {
        return $this->hasVotes()
            ? 'این گزینه رأی دارد و حذف نمی‌شود؛ حذف آن رأی‌های ثبت‌شده را نابود می‌کند.'
            : null;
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
