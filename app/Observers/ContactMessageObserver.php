<?php

namespace App\Observers;

use App\Models\ContactMessage;
use App\Services\Contact\UnreadContactMessagesCounter;

/** پاک‌کردن شمارنده‌ی پیام‌های خوانده‌نشده با هر تغییر یا حذف پیام (نشان منوی پنل کهنه نماند) */
class ContactMessageObserver
{
    public function saved(ContactMessage $message): void
    {
        UnreadContactMessagesCounter::flush();
    }

    public function deleted(ContactMessage $message): void
    {
        UnreadContactMessagesCounter::flush();
    }
}
