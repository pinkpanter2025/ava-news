<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * پیش‌نویس خودکار یک فرم پنل برای یک کاربر (فقط خود همان کاربر آن را می‌بیند)
 *
 * @property int $id
 * @property int $user_id
 * @property string $form_key
 * @property array<string, mixed> $data
 * @property CarbonInterface $saved_at
 */
#[Fillable(['user_id', 'form_key', 'data', 'saved_at'])]
#[Hidden(['data'])]
class FormDraft extends Model
{
    /** پیش‌نویس رهاشده بعد از این مدت پاک می‌شود (روز) */
    public const RETENTION_DAYS = 30;

    /** سقف حجم پیش‌نویس (بایت JSON)؛ متن خبر طولانی هم کمتر از این است */
    public const MAX_BYTES = 1_048_576;

    protected function casts(): array
    {
        return [
            'data' => 'array',
            'saved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
