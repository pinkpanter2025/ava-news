<?php

namespace App\Policies;

use App\Models\MenuItem;
use App\Models\User;

/** سطح دسترسی آیتم‌های منو: دیدن با menus.view و هر تغییر با menus.update */
class MenuItemPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('menus.view');
    }

    public function view(User $user, MenuItem $item): bool
    {
        return $user->can('menus.view');
    }

    public function create(User $user): bool
    {
        return $user->can('menus.update');
    }

    public function update(User $user, MenuItem $item): bool
    {
        return $user->can('menus.update');
    }

    public function delete(User $user, MenuItem $item): bool
    {
        return $user->can('menus.update');
    }

    /** جابه‌جایی ترتیب و روشن/خاموش کردن (کلی، بدون رکورد) */
    public function manage(User $user): bool
    {
        return $user->can('menus.update');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('menus.update');
    }
}
