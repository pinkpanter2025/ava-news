<?php

namespace App\Policies;

use App\Models\NewsletterSubscriber;
use App\Models\User;

/** سطح دسترسی مشترکین خبرنامه (newsletter.*)؛ خروجی فایل جدا و فقط دبیر به بالا (داده شخصی) */
class NewsletterSubscriberPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('newsletter.view');
    }

    public function view(User $user, NewsletterSubscriber $subscriber): bool
    {
        return $user->can('newsletter.view');
    }

    public function create(User $user): bool
    {
        return $user->can('newsletter.create');
    }

    public function delete(User $user, NewsletterSubscriber $subscriber): bool
    {
        return $user->can('newsletter.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('newsletter.delete');
    }

    /** ارسال خبرنامه به مشترکین فعال (فقط با سرویس ایمیل روشن کار می‌کند) */
    public function send(User $user): bool
    {
        return $user->can('newsletter.send');
    }

    /** خروجی CSV/اکسل فهرست مشترکین */
    public function export(User $user): bool
    {
        return $user->can('newsletter.export');
    }
}
