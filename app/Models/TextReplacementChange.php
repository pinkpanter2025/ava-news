<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * یک فیلدِ عوض‌شده در یک اجرای «جایگزینی متن»؛ متن قبل و بعد برای برگرداندن نگه داشته می‌شود.
 *
 * @property int $id
 * @property int $run_id
 * @property string $item_key
 * @property string $before
 * @property string $after
 * @property int $occurrences
 * @property bool $reverted
 */
#[Fillable(['run_id', 'item_key', 'before', 'after', 'occurrences', 'reverted'])]
class TextReplacementChange extends Model
{
    protected function casts(): array
    {
        return ['reverted' => 'boolean'];
    }

    /** @return BelongsTo<TextReplacementRun, $this> */
    public function run(): BelongsTo
    {
        return $this->belongsTo(TextReplacementRun::class, 'run_id');
    }
}
