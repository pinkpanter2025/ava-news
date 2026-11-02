<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * نسخه ذخیره‌شده از یک خبر
 *
 * @property int $id
 * @property int $news_id
 * @property int|null $user_id
 * @property array<string, mixed> $data
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['news_id', 'user_id', 'data'])]
// متن کامل نسخه و شناسه کاربر فقط برای پنل است و به خروجی JSON نمی‌رود
#[Hidden(['data', 'user_id'])]
class Revision extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'data' => 'array',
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
