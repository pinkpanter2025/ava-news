<?php

namespace App\Models;

use App\Observers\ContactMessageObserver;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * پیام فرم تماس
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property string $subject
 * @property string $body
 * @property bool $is_read
 * @property CarbonInterface|null $replied_at
 * @property int|null $replied_by
 * @property string|null $reply_body
 */
#[Fillable(['name', 'email', 'subject', 'body', 'is_read', 'replied_at', 'replied_by', 'reply_body'])]
// ایمیل مخاطب و شناسه پاسخ‌دهنده فقط در پنل دیده می‌شوند و هرگز در JSON عمومی نمی‌آیند
#[Hidden(['email', 'replied_by'])]
#[ObservedBy(ContactMessageObserver::class)]
class ContactMessage extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_read' => 'boolean',
            'replied_at' => 'datetime',
        ];
    }

    /** آیا به این پیام پاسخ داده شده است؟ */
    public function isReplied(): bool
    {
        return $this->replied_at !== null;
    }

    /**
     * کاربر پاسخ‌دهنده
     *
     * @return BelongsTo<User, $this>
     */
    public function repliedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'replied_by');
    }
}
