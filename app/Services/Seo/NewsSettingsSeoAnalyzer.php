<?php

namespace App\Services\Seo;

use App\Enums\NewsStatus;
use App\Enums\NewsType;

/** معیارهای تنظیمات خبر که در داده‌ی ساختاریافته یا بهینه‌سازی تصویر و برچسب اثر دارند. */
final class NewsSettingsSeoAnalyzer
{
    /**
     * فقط فیلدهای تب تنظیمات تحلیل می‌شوند؛ تیتر، نامک و متن در نوارهای تب‌های زبانی می‌مانند.
     *
     * @param  array<string, mixed>  $state
     */
    public function analyze(array $state, string $locale): SeoReport
    {
        $tags = $state['tags'] ?? [];
        $tagCount = is_array($tags) ? count(array_filter($tags, 'is_scalar')) : 0;
        $image = $state['featured_image'] ?? null;
        $hasImage = is_array($image) ? $image !== [] : (is_string($image) && $image !== '');
        $hasAlt = $hasImage && trim((string) data_get($state, "featured_alt.{$locale}", '')) !== '';
        $type = $state['type'] ?? null;
        $status = $state['status'] ?? null;
        $status = $status instanceof NewsStatus ? $status->value : $status;
        $requiresPublishedAt = in_array($status, [NewsStatus::Published->value, NewsStatus::Scheduled->value], true);
        $hasPublishedAt = filled($state['published_at'] ?? null);

        $checks = [
            $this->check('settings_category', filled($state['category_id'] ?? null), 15, 'دسته برای بخش خبر در داده‌های ساختاریافته انتخاب شده است.', 'دسته‌ای برای خبر انتخاب نشده است.', 'دسته‌ی مرتبط خبر را انتخاب کنید.'),
            $this->check('settings_tags', $tagCount >= 2, 20, 'تعداد برچسب‌های مرتبط کافی است.', 'تعداد برچسب‌ها '.($tagCount).' است.', 'حداقل دو برچسب مرتبط انتخاب کنید.'),
            $this->check('settings_image', $hasImage, 15, 'تصویر اصلی برای خبر انتخاب شده است.', 'تصویر اصلی انتخاب نشده است.', 'یک تصویر اصلی مرتبط انتخاب کنید.'),
            $this->check(
                'settings_image_alt',
                $hasAlt,
                15,
                'تصویر اصلی متن جایگزین این زبان را دارد.',
                'تصویر اصلی متن جایگزین این زبان را ندارد.',
                'برای تصویر اصلی متن جایگزین مرتبط به همین زبان بنویسید.',
            ),
            $this->check('settings_type', is_string($type) && NewsType::tryFrom($type) !== null, 10, 'نوع محتوا برای داده‌ی ساختاریافته مشخص است.', 'نوع محتوای خبر مشخص نشده است.', 'نوع درست محتوا را انتخاب کنید.'),
            $this->check('settings_author', filled($state['author_id'] ?? null), 10, 'نویسنده‌ی خبر برای داده‌ی ساختاریافته مشخص است.', 'نویسنده‌ی خبر انتخاب نشده است.', 'نویسنده‌ی خبر را مشخص کنید.'),
            $this->check(
                'settings_published_at',
                ! $requiresPublishedAt || $hasPublishedAt,
                15,
                $hasPublishedAt ? 'تاریخ انتشار برای داده‌ی ساختاریافته ثبت شده است.' : 'تاریخ برای پیش‌نویس هنگام انتشار ثبت می‌شود.',
                'خبر منتشرشده یا زمان‌بندی‌شده تاریخ انتشار ندارد.',
                'تاریخ و ساعت انتشار را تنظیم کنید.',
            ),
        ];

        return new SeoReport(
            array_sum(array_map(fn (SeoCheck $check): int => $check->passed ? $check->weight : 0, $checks)),
            $checks,
        );
    }

    private function check(string $key, bool $passed, int $weight, string $success, string $failure, string $advice): SeoCheck
    {
        return new SeoCheck($key, $passed, $weight, $passed ? $success : $failure, $advice);
    }
}
