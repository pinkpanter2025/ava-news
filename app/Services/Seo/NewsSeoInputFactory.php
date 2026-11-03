<?php

namespace App\Services\Seo;

use App\Models\News;
use App\Support\Slug;

/**
 * ساخت ورودی SeoAnalyzer از دو منبع: خبر ذخیره‌شده (بهینه‌ساز و ذخیره‌ی امتیاز) و state خام فرم (نوار زنده).
 * چرا جدا از SeoAnalyzer: خود تحلیل‌گر نباید از مدل یا Filament خبر داشته باشد.
 */
class NewsSeoInputFactory
{
    /**
     * @param  int|null  $tagCount  اگر قبلاً با withCount محاسبه شده (بدون N+1 در محاسبه‌ی گروهی)؛ null یعنی از دیتابیس
     */
    public function fromNews(News $news, string $locale, ?int $tagCount = null): SeoInput
    {
        $text = fn (string $field): string => (string) $news->getTranslation($field, $locale, false);
        $media = $news->featured_media_id === null ? null : $news->featuredMedia;

        return new SeoInput(
            locale: $locale,
            title: $text('title'),
            lead: $text('lead'),
            bodyHtml: $text('body'),
            slug: $text('slug'),
            seoTitle: $text('seo_title'),
            seoDescription: $text('seo_description'),
            focusKeyword: $text('focus_keyword'),
            hasFeaturedImage: $media !== null,
            hasFeaturedAlt: $media !== null && trim((string) $media->getTranslation('alt', $locale, false)) !== '',
            tagCount: $tagCount ?? (int) ($news->getAttribute('tags_count') ?? $news->tags()->count()),
        );
    }

    /**
     * از state خام فرم خبر. فیلدها همان کلیدهای فرم‌اند؛ مقدار خالی یا نوع نامنتظره (آرایه‌ی آپلود) امن مدیریت می‌شود.
     *
     * @param  array<string, mixed>  $state
     */
    public function fromFormState(array $state, string $locale): SeoInput
    {
        $text = function (string $field) use ($state, $locale): string {
            $value = data_get($state, "{$field}.{$locale}");

            return is_string($value) ? $value : '';
        };

        $title = $text('title');
        $image = $state['featured_image'] ?? null;
        $tags = $state['tags'] ?? [];

        return new SeoInput(
            locale: $locale,
            title: $title,
            lead: $text('lead'),
            bodyHtml: $text('body'),
            // نامک خالی در ذخیره از تیتر ساخته می‌شود؛ نوار زنده هم همان را فرض می‌کند
            slug: trim($text('slug')) !== '' ? $text('slug') : ($locale === 'fa' ? Slug::persian($title) : Slug::english($title)),
            seoTitle: $text('seo_title'),
            seoDescription: $text('seo_description'),
            focusKeyword: $text('focus_keyword'),
            hasFeaturedImage: is_array($image) ? $image !== [] : (is_string($image) && $image !== ''),
            hasFeaturedAlt: trim((string) data_get($state, "featured_alt.{$locale}", '')) !== '',
            tagCount: is_array($tags) ? count($tags) : 0,
        );
    }
}
