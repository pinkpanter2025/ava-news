<?php

namespace App\Services\Seo;

/**
 * ورودی تحلیل سئوی یک زبان از یک خبر.
 * چرا شیء جدا: SeoAnalyzer هم از فرم زنده (state خام) و هم از مدل ذخیره‌شده (نوار سئو و بهینه‌ساز) تغذیه می‌شود
 * و نباید به Filament یا Eloquent وابسته باشد.
 */
final readonly class SeoInput
{
    /**
     * @param  string  $bodyHtml  متن خبر (HTML پاک‌سازی‌شده یا خام فرم)
     * @param  string  $slug  نامک نهایی؛ اگر خالی باشد از تیتر ساخته می‌شود
     */
    public function __construct(
        public string $locale,
        public string $title,
        public string $lead,
        public string $bodyHtml,
        public string $slug,
        public string $seoTitle,
        public string $seoDescription,
        public string $focusKeyword,
        public bool $hasFeaturedImage,
        public bool $hasFeaturedAlt,
        public int $tagCount,
    ) {}
}
