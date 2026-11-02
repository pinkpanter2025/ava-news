<?php

namespace App\Policies;

use App\Models\Menu;
use App\Models\User;

/**
 * سطح دسترسی منوها: فقط دیدن و ویرایش دو منوی ثابت (هدر و فوتر).
 * ساخت و حذف منو برای همه بسته است؛ جایگاه‌های منو ثابت‌اند.
 */
class MenuPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('menus.view');
    }

    public function view(User $user, Menu $menu): bool
    {
        return $user->can('menus.view');
    }

    public function update(User $user, Menu $menu): bool
    {
        return $user->can('menus.update');
    }
}
