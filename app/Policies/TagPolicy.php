<?php

namespace App\Policies;

use App\Models\Tag;
use App\Models\User;

/** سطح دسترسی برچسب‌ها (tags.*)؛ ادغام دسترسی جدا دارد چون چند خبر را یک‌جا تغییر می‌دهد */
class TagPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('tags.view');
    }

    public function view(User $user, Tag $tag): bool
    {
        return $user->can('tags.view');
    }

    public function create(User $user): bool
    {
        return $user->can('tags.create');
    }

    public function update(User $user, Tag $tag): bool
    {
        return $user->can('tags.update');
    }

    public function delete(User $user, Tag $tag): bool
    {
        return $user->can('tags.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('tags.delete');
    }

    /** ادغام این برچسب در برچسب دیگر */
    public function merge(User $user, Tag $tag): bool
    {
        return $user->can('tags.merge');
    }
}
