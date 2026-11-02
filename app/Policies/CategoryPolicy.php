<?php

namespace App\Policies;

use App\Models\Category;
use App\Models\User;

/**
 * سطح دسترسی دسته‌ها: فقط دسترسی‌های spatie (categories.*)؛ آن‌ها به نقش‌های دبیر به بالا داده شده‌اند.
 * قفل «دسته دارای خبر/زیردسته حذف نمی‌شود» وابسته به داده است و در سرویس و observer اعمال می‌شود، نه اینجا،
 * تا کاربر به‌جای دکمه‌ی ناپدید، پیام فارسی روشن ببیند.
 * حذف دائمی فقط با categories.force_delete است که به مدیر کل داده شده.
 */
class CategoryPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('categories.view');
    }

    public function view(User $user, Category $category): bool
    {
        return $user->can('categories.view');
    }

    public function create(User $user): bool
    {
        return $user->can('categories.create');
    }

    public function update(User $user, Category $category): bool
    {
        return ! $category->trashed() && $user->can('categories.update');
    }

    public function delete(User $user, Category $category): bool
    {
        return ! $category->trashed() && $user->can('categories.delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('categories.delete');
    }

    /** جابه‌جایی ترتیب با کشیدن و رها کردن */
    public function reorder(User $user): bool
    {
        return $user->can('categories.update');
    }

    public function restore(User $user, Category $category): bool
    {
        return $user->can('categories.restore');
    }

    public function restoreAny(User $user): bool
    {
        return $user->can('categories.restore');
    }

    public function forceDelete(User $user, Category $category): bool
    {
        return $user->can('categories.force_delete');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->can('categories.force_delete');
    }
}
