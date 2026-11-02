<?php

namespace App\Policies;

use App\Models\Poll;
use App\Models\User;

/**
 * سطح دسترسی نظرسنجی (polls.*)؛ همه به دبیر به بالا داده شده است.
 * قفل «نظرسنجی/گزینه‌ی دارای رأی حذف نمی‌شود» وابسته به داده است و در مدل/observer اعمال می‌شود تا پیام فارسی روشن نشان داده شود.
 */
class PollPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('polls.view');
    }

    public function view(User $user, Poll $poll): bool
    {
        return $user->can('polls.view');
    }

    public function create(User $user): bool
    {
        return $user->can('polls.create');
    }

    public function update(User $user, Poll $poll): bool
    {
        return $user->can('polls.update');
    }

    public function delete(User $user, Poll $poll): bool
    {
        return $user->can('polls.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('polls.delete');
    }
}
