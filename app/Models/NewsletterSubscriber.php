<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * مشترک خبرنامه
 *
 * @property int $id
 * @property string $email
 * @property CarbonInterface|null $confirmed_at
 * @property CarbonInterface|null $unsubscribed_at
 */
#[Fillable(['email', 'user_id', 'confirmed_at', 'unsubscribed_at'])]
class NewsletterSubscriber extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'confirmed_at' => 'datetime',
            'unsubscribed_at' => 'datetime',
        ];
    }

    /**
     * مشترک فعال: ایمیلش تأیید شده و اشتراکش را لغو نکرده (گیرنده‌ی واقعی خبرنامه)
     *
     * @param  Builder<NewsletterSubscriber>  $query
     * @return Builder<NewsletterSubscriber>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNotNull('confirmed_at')->whereNull('unsubscribed_at');
    }

    /** برچسب فارسی وضعیت برای فهرست و خروجی */
    public function statusLabel(): string
    {
        return match (true) {
            $this->unsubscribed_at !== null => 'لغو شده',
            $this->confirmed_at !== null => 'فعال',
            default => 'تأیید نشده',
        };
    }

    /**
     * رابطه user
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
