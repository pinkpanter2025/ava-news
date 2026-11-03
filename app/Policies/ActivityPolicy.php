<?php

namespace App\Policies;

use App\Models\User;
use Spatie\Activitylog\Models\Activity;

/**
 * لاگ فعالیت (activity.view: سردبیر و مدیر کل): فقط مشاهده.
 * لاگ ثبت‌شده هرگز ویرایش یا حذف نمی‌شود؛ متدهای نوشتن صریحاً false هستند (نبودن متد در Filament یعنی «مجاز»).
 */
class ActivityPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('activity.view');
    }

    public function view(User $user, Activity $activity): bool
    {
        return $user->can('activity.view');
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, Activity $activity): bool
    {
        return false;
    }

    public function delete(User $user, Activity $activity): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
