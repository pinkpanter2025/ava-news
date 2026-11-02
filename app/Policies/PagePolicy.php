<?php

namespace App\Policies;

use App\Models\Page;
use App\Models\User;

/** سطح دسترسی صفحات ثابت (pages.*)؛ حذف فقط نرم است و حذف دائمی از پنل وجود ندارد */
class PagePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('pages.view');
    }

    public function view(User $user, Page $page): bool
    {
        return $user->can('pages.view');
    }

    public function create(User $user): bool
    {
        return $user->can('pages.create');
    }

    public function update(User $user, Page $page): bool
    {
        return ! $page->trashed() && $user->can('pages.update');
    }

    public function delete(User $user, Page $page): bool
    {
        return ! $page->trashed() && $user->can('pages.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('pages.delete');
    }

    public function restore(User $user, Page $page): bool
    {
        return $user->can('pages.restore');
    }

    public function restoreAny(User $user): bool
    {
        return $user->can('pages.restore');
    }

    /** حذف دائمی صفحه از پنل ممکن نیست (حفظ داده) */
    public function forceDelete(User $user, Page $page): bool
    {
        return false;
    }

    public function forceDeleteAny(User $user): bool
    {
        return false;
    }
}
