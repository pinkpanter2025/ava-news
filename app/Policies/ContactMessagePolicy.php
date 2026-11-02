<?php

namespace App\Policies;

use App\Models\ContactMessage;
use App\Models\User;

/**
 * سطح دسترسی پیام‌های تماس: دیدن و پاسخ برای دبیر به بالا؛ حذف فقط مدیر کل.
 * چرا حذف محدود: جدول حذف نرم ندارد و حذف پیام برگشت‌ناپذیر است (قانون حفظ داده).
 */
class ContactMessagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('contact_messages.view');
    }

    public function view(User $user, ContactMessage $message): bool
    {
        return $user->can('contact_messages.view');
    }

    /** علامت‌گذاری خوانده/نخوانده */
    public function update(User $user, ContactMessage $message): bool
    {
        return $user->can('contact_messages.view');
    }

    /** پاسخ با ایمیل؛ هر پیام یک‌بار پاسخ داده می‌شود */
    public function reply(User $user, ContactMessage $message): bool
    {
        return ! $message->isReplied() && $user->can('contact_messages.reply');
    }

    public function delete(User $user, ContactMessage $message): bool
    {
        return $user->can('contact_messages.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('contact_messages.delete');
    }
}
