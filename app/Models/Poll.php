<?php

namespace App\Models;

use App\Models\Concerns\SanitizesTranslations;
use App\Observers\PollObserver;
use App\Support\PersianFormat;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * نظرسنجی (دوزبانه، با اتصال اختیاری به یک خبر)
 *
 * @property int $id
 * @property bool $is_active
 * @property int|null $news_id
 * @property CarbonInterface|null $starts_at
 * @property CarbonInterface|null $ends_at
 */
#[Fillable(['question', 'is_active', 'news_id', 'starts_at', 'ends_at'])]
#[ObservedBy(PollObserver::class)]
class Poll extends Model
{
    use SanitizesTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['question'];

    /** سؤال نظرسنجی متن ساده است */
    protected function htmlTranslatableFields(): array
    {
        return [];
    }

    protected function plainTextTranslatableFields(): array
    {
        return ['question'];
    }

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * دلیل ممنوع بودن حذف، یا null اگر مجاز است.
     * چرا: رأی‌ها با حذف نظرسنجی (cascade دیتابیس) برای همیشه از بین می‌روند؛ نظرسنجی دارای رأی فقط غیرفعال می‌شود.
     */
    public function deletionBlockReason(): ?string
    {
        $votes = $this->votes()->count();

        return $votes > 0
            ? 'این نظرسنجی '.PersianFormat::number($votes).' رأی دارد و حذف نمی‌شود. به‌جای حذف، آن را غیرفعال کنید.'
            : null;
    }

    /**
     * خبر متصل؛ خبر حذف‌نرم‌شده هم برگردانده می‌شود (اتصال نمایشی است و عنوان خبر در پنل باید دیده شود)
     *
     * @return BelongsTo<News, $this>
     */
    public function news(): BelongsTo
    {
        return $this->belongsTo(News::class)->withTrashed();
    }

    /**
     * رابطه options
     *
     * @return HasMany<PollOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class)->orderBy('sort_order')->orderBy('id');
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
