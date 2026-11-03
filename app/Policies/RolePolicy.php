<?php

namespace App\Policies;

use App\Models\User;
use App\Support\RoleLabels;
use Spatie\Permission\Models\Role;

/** نقش‌ها و دسترسی‌ها: فقط مدیر کل (نقش و دسترسی roles.manage هر دو لازم است) */
class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasRole(RoleLabels::SUPER_ADMIN) && $user->can('roles.manage');
    }

    public function manage(User $user): bool
    {
        return $user->hasRole(RoleLabels::SUPER_ADMIN) && $user->can('roles.manage');
    }

    public function update(User $user, Role $role): bool
    {
        return $role->name !== RoleLabels::SUPER_ADMIN && $this->manage($user);
    }
}
