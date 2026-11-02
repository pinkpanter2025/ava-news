<?php

namespace App\Models;

use App\Enums\CommentStatus;
use App\Observers\CommentObserver;
use App\Policies\CommentPolicy;
use App\Services\Content\ContentSanitizer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * دیدگاه کاربر یا مهمان، یا پاسخ رسمی «آوا نیوز»
 *
 * @property int $id
 * @property int $news_id
 * @property int|null $user_id
 * @property int|null $parent_id
 * @property string|null $guest_name
 * @property string $body
 * @property CommentStatus $status
 * @property bool $is_staff_reply
 */
#[Fillable(['news_id', 'user_id', 'parent_id', 'guest_name', 'guest_email', 'body', 'status', 'is_staff_reply', 'ip'])]
// ایمیل و آی‌پی مهمان فقط در پنل دیده می‌شود. user_id هم مخفی است چون در پاسخ رسمی، کاربر داخلی پاسخ‌دهنده است
// و نباید در JSON سایت عمومی لو برود؛ سایت عمومی فقط displayName را نشان می‌دهد.
#[Hidden(['ip', 'guest_email', 'user_id'])]
#[ObservedBy(CommentObserver::class)]
#[UsePolicy(CommentPolicy::class)]
class Comment extends Model
{
    use SoftDeletes;

    /** نام ثابت نمایش پاسخ رسمی در سایت عمومی (نام کاربر پاسخ‌دهنده هرگز نمایش داده نمی‌شود) */
    public const STAFF_DISPLAY_NAME = 'پاسخ آوا نیوز';

    /** سقف طول متن نظر (نویسه) */
    public const MAX_BODY_LENGTH = 2000;

    /** مقدار پیش‌فرض ستون‌ها تا نظر تازه‌ساخته‌شده هم قبل از خواندن دوباره وضعیت داشته باشد */
    protected $attributes = [
        'status' => 'pending',
        'is_staff_reply' => false,
    ];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'status' => CommentStatus::class,
            'is_staff_reply' => 'boolean',
        ];
    }

    /**
     * متن نظر همیشه متن ساده ذخیره می‌شود (همه تگ‌ها حذف، entity نرمال، فاصله‌ها مرتب).
     * چرا در مدل: نظر از چند مسیر می‌آید (فرم سایت، پاسخ پنل، seeder) و هیچ مسیری نباید HTML را وارد دیتابیس کند.
     *
     * @return Attribute<string, string>
     */
    protected function body(): Attribute
    {
        return Attribute::set(fn (mixed $value): string => app(ContentSanitizer::class)->multilineText((string) $value));
    }

    /**
     * نام نمایشی مهمان: تک‌خطی و بدون تگ.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function guestName(): Attribute
    {
        return Attribute::set(fn (mixed $value): ?string => is_string($value) && trim($value) !== ''
            ? app(ContentSanitizer::class)->singleLineText($value)
            : null);
    }

    /**
     * نامی که کنار نظر نمایش داده می‌شود: پاسخ رسمی «پاسخ آوا نیوز»، کاربر عضو با نام خودش، مهمان با نام واردشده.
     * چرا اینجا: سایت عمومی فقط همین را می‌خواند و هرگز به user_id پاسخ‌دهنده داخلی نیاز پیدا نمی‌کند.
     * نیاز به رابطه user دارد (در فهرست‌ها eager load می‌شود تا N+1 نشود).
     */
    public function displayName(): string
    {
        if ($this->is_staff_reply) {
            return self::STAFF_DISPLAY_NAME;
        }

        if ($this->user_id !== null) {
            return $this->user->name;
        }

        return ($this->guest_name ?? '') !== '' ? (string) $this->guest_name : 'مهمان';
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

    /**
     * خبر نظر حتی اگر حذف نرم شده باشد (برای فهرست پنل، تا نظر یتیم نشود)
     *
     * @return BelongsTo<News, $this>
     */
    public function newsWithTrashed(): BelongsTo
    {
        return $this->belongsTo(News::class, 'news_id')->withTrashed();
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

    /**
     * رابطه parent
     *
     * @return BelongsTo<Comment, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(Comment::class, 'parent_id');
    }

    /**
     * رابطه replies
     *
     * @return HasMany<Comment, $this>
     */
    public function replies(): HasMany
    {
        return $this->hasMany(Comment::class, 'parent_id');
    }
}
