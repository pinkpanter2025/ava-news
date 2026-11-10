<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * یک اجرای ابزار «جایگزینی متن».
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $find
 * @property string $replace
 * @property array{whole_word: bool, case_sensitive: bool, scopes: list<string>, slugs: bool, excluded: list<string>} $options
 * @property string $status pending | running | done | failed | reverted
 * @property int $total
 * @property int $processed
 * @property int $changed
 * @property int $occurrences
 * @property string|null $error
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $reverted_at
 * @property int|null $reverted_by
 * @property Carbon|null $created_at
 */
#[Fillable(['user_id', 'find', 'replace', 'options', 'status', 'total', 'processed', 'changed', 'occurrences', 'error', 'started_at', 'finished_at', 'reverted_at', 'reverted_by'])]
class TextReplacementRun extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_DONE = 'done';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REVERTED = 'reverted';

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'reverted_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<TextReplacementChange, $this> */
    public function changes(): HasMany
    {
        return $this->hasMany(TextReplacementChange::class, 'run_id');
    }

    public function isActive(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_RUNNING], true);
    }

    /** اجرای تمام‌شده (یا نیمه‌کاره‌مانده) که تغییر برنگشته دارد، برگرداندنی است */
    public function canBeReverted(): bool
    {
        return in_array($this->status, [self::STATUS_DONE, self::STATUS_FAILED], true)
            && $this->changes()->where('reverted', false)->exists();
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'در صف',
            self::STATUS_RUNNING => 'در حال اجرا',
            self::STATUS_DONE => 'انجام شد',
            self::STATUS_FAILED => 'ناموفق',
            self::STATUS_REVERTED => 'برگردانده شد',
            default => $this->status,
        };
    }

    public function percent(): int
    {
        return $this->total > 0 ? (int) min(100, floor($this->processed * 100 / $this->total)) : ($this->isActive() ? 0 : 100);
    }
}
