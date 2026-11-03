<?php

namespace App\Policies;

use App\Models\AiJob;
use App\Models\User;

/**
 * کارهای هوش مصنوعی (هزینه و خطا): فقط مشاهده و فقط مدیر کل.
 * متدهای نوشتن عمداً صریحاً false هستند: Filament اگر متدی نباشد اجازه را «مجاز» حساب می‌کند.
 */
class AiJobPolicy
{
    private function allows(User $user): bool
    {
        return $user->hasRole('super_admin') && $user->can('ai.manage');
    }

    public function viewAny(User $user): bool
    {
        return $this->allows($user);
    }

    public function view(User $user, AiJob $job): bool
    {
        return $this->allows($user);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, AiJob $job): bool
    {
        return false;
    }

    public function delete(User $user, AiJob $job): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
