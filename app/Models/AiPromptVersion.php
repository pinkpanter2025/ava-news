<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * یک نسخه‌ی ذخیره‌شده‌ی دستور هوش مصنوعی یا قوانین تحریریه
 *
 * @property int $id
 * @property string $prompt_key
 * @property string $body
 * @property int|null $user_id
 * @property CarbonInterface|null $created_at
 */
#[Fillable(['prompt_key', 'body'])]
class AiPromptVersion extends Model
{
    /** فقط created_at دارد (نسخه هرگز ویرایش نمی‌شود) */
    public const UPDATED_AT = null;

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
