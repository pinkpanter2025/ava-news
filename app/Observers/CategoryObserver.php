<?php

namespace App\Observers;

use App\Models\Category;
use App\Services\Cache\SiteCache;

/**
 * قفل حذف دسته و پاک‌کردن کش سایت.
 * چرا observer: ساخت، ویرایش، حذف و تغییر ترتیب از چند مسیر می‌آید (فرم، دکمه فعال/غیرفعال، عملیات گروهی)
 * و همه باید کش دسته‌ها را تازه کنند و حذف دسته‌ی دارای خبر را رد کنند.
 */
class CategoryObserver
{
    public function __construct(private readonly SiteCache $cache) {}

    /**
     * حذف دسته‌ی دارای خبر یا زیردسته در لایه مدل هم متوقف می‌شود (false = لغو عملیات)،
     * تا هیچ مسیر دیگری (کنسول، API آینده) نتواند قفل پنل را دور بزند.
     */
    public function deleting(Category $category): ?bool
    {
        return $category->deletionBlockReason($category->isForceDeleting()) === null ? null : false;
    }

    public function saved(Category $category): void
    {
        $this->cache->forgetCategories();
    }

    public function deleted(Category $category): void
    {
        $this->cache->forgetCategories();
    }

    public function restored(Category $category): void
    {
        $this->cache->forgetCategories();
    }

    public function forceDeleted(Category $category): void
    {
        $this->cache->forgetCategories();
    }
}
