<?php

namespace App\Policies;

use App\Models\NotFoundLog;
use App\Models\User;

/**
 * لاگ ۴۰۴ (redirects.view): فقط مشاهده.
 * متدهای نوشتن عمداً صریحاً false هستند: Filament اگر متدی نباشد اجازه را «مجاز» حساب می‌کند.
 */
class NotFoundLogPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('redirects.view');
    }

    public function view(User $user, NotFoundLog $log): bool
    {
        return $user->can('redirects.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, NotFoundLog $log): bool
    {
        return false;
    }

    public function delete(User $user, NotFoundLog $log): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
