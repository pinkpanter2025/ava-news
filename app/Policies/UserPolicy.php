<?php

namespace App\Policies;

use App\Models\User;
use App\Support\RoleLabels;

/**
 * مدیریت کاربران: فقط مدیر کل.
 * چرا بررسی نقش، نه فقط دسترسی: دسترسی users.* را می‌شود دستی به نقش دیگر داد، ولی مدیریت کاربران (و تعیین رمز) نباید از آن باز شود.
 * قواعد دقیق‌تر (ویرایش خود، آخرین مدیر کل) در UserService اجبار می‌شود.
 */
class UserPolicy
{
    private function allows(User $user): bool
    {
        return $user->hasRole(RoleLabels::SUPER_ADMIN);
    }

    public function viewAny(User $user): bool
    {
        return $this->allows($user);
    }

    public function view(User $user, User $target): bool
    {
        return $this->allows($user);
    }

    public function create(User $user): bool
    {
        return $this->allows($user);
    }

    public function update(User $user, User $target): bool
    {
        return $this->allows($user);
    }

    public function delete(User $user, User $target): bool
    {
        return $this->allows($user);
    }

    public function deleteAny(User $user): bool
    {
        return false; // حذف گروهی کاربر وجود ندارد؛ هر حذف جدا و با قواعد آخرین مدیر کل بررسی می‌شود
    }
}
