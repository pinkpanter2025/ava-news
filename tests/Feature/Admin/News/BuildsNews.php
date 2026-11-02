<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/** ساخت داده نمونه برای تست‌های اخبار پنل */
trait BuildsNews
{
    private int $newsSequence = 0;

    protected function setUpNews(): void
    {
        $this->setUpAdminPanel();
        Cache::flush();
        // تست‌ها هرگز در storage واقعی نمی‌نویسند
        Storage::fake('public');
    }

    protected function makeCategory(string $name = 'سیاسی', ?int $parentId = null, bool $active = true): Category
    {
        $this->newsSequence++;

        return Category::create([
            'name' => ['fa' => $name, 'en' => "Category {$this->newsSequence}"],
            'slug' => ['fa' => "dasteh-{$this->newsSequence}", 'en' => "category-{$this->newsSequence}"],
            'parent_id' => $parentId,
            'is_active' => $active,
        ]);
    }

    protected function makeMedia(?User $uploader = null): Media
    {
        $this->newsSequence++;

        // فایل واقعی روی دیسک تستی؛ فرم آپلود فایل ناموجود را از وضعیت حذف می‌کند
        Storage::disk('public')->put("media/test/{$this->newsSequence}.webp", 'x');

        return Media::create([
            'path' => "media/test/{$this->newsSequence}.webp",
            'disk' => 'public',
            'mime' => 'image/webp',
            'size' => 1000,
            'width' => 100,
            'height' => 80,
            'sizes' => ['thumb' => ['path' => "media/test/{$this->newsSequence}-thumb.webp", 'width' => 50, 'height' => 40]],
            'uploaded_by' => $uploader?->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    protected function makeNews(User $author, NewsStatus $status = NewsStatus::Draft, array $overrides = [], bool $withImage = true): News
    {
        $this->newsSequence++;
        $category = Category::query()->first() ?? $this->makeCategory();

        // خبر زمان‌بندی‌شده باید تاریخ آینده داشته باشد (قانون NewsObserver)
        if ($status === NewsStatus::Scheduled) {
            $overrides += ['published_at' => now()->addDay()];
        }

        // مقدارهای ورودی تست روی پیش‌فرض‌ها اولویت دارند
        return News::create($overrides + [
            'title' => ['fa' => "عنوان نمونه {$this->newsSequence}", 'en' => "Sample {$this->newsSequence}"],
            'body' => ['fa' => '<p>متن خبر</p>', 'en' => '<p>body</p>'],
            'slug' => ['fa' => "khabar-{$this->newsSequence}", 'en' => "news-{$this->newsSequence}"],
            'status' => $status,
            'category_id' => $category->id,
            'author_id' => $author->id,
            'featured_media_id' => $withImage ? $this->makeMedia()->id : null,
        ]);
    }

    /**
     * داده معتبر فرم خبر (فارسی)
     *
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function formData(Category $category, array $overrides = []): array
    {
        return $overrides + [
            'title' => ['fa' => 'تیتر آزمایشی', 'en' => null],
            'slug' => ['fa' => null, 'en' => null],
            'body' => ['fa' => '<p>متن آزمایشی خبر</p>', 'en' => null],
            'category_id' => $category->id,
            'type' => 'text',
        ];
    }
}
