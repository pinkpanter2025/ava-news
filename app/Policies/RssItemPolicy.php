<?php

namespace App\Policies;

use App\Models\RssItem;
use App\Models\User;

/**
 * آیتم‌های خام RSS؛ فقط مشاهده (rss.view)، سردبیر و مدیر کل.
 * متدهای نوشتن عمداً صریحاً false هستند: Filament اگر متدی در policy نباشد اجازه را «مجاز» حساب می‌کند.
 */
class RssItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('rss.view');
    }

    public function view(User $user, RssItem $item): bool
    {
        return $user->can('rss.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, RssItem $item): bool
    {
        return false;
    }

    public function delete(User $user, RssItem $item): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
