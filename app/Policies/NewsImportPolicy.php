<?php

namespace App\Policies;

use App\Models\NewsImport;
use App\Models\User;

/**
 * دسترسی به ایمپورت اخبار: فقط دبیر به بالا (دارندگان news.publish، قرارداد پروژه).
 * ایمپورت خبر می‌سازد (pending) ولی هرگز منتشر نمی‌کند؛ با این حال چون یک‌جا ۵۰۰ خبر وارد می‌کند، به خبرنگار داده نمی‌شود.
 */
class NewsImportPolicy
{
    public function viewAny(User $user): bool
    {
        return NewsPolicy::managesAll($user);
    }

    public function view(User $user, NewsImport $import): bool
    {
        return NewsPolicy::managesAll($user);
    }

    public function create(User $user): bool
    {
        return NewsPolicy::managesAll($user);
    }
}
