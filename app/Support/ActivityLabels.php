<?php

namespace App\Support;

/** برچسب‌های فارسی «نوع» و «موضوع» رویدادها در لاگ فعالیت (کلیدی که اینجا نباشد خام نمایش داده می‌شود) */
final class ActivityLabels
{
    /** @var array<string, string> log_name ← نوع */
    public const TYPES = [
        'auth' => 'ورود و خروج',
        'news' => 'اخبار',
        'ads' => 'تبلیغات',
        'ai' => 'هوش مصنوعی',
        'newsletter' => 'خبرنامه',
        'prices' => 'قیمت‌ها',
        'redirects' => 'ریدایرکت‌ها',
        'roles' => 'نقش‌ها و دسترسی‌ها',
        'users' => 'کاربران',
        'contact' => 'پیام‌های تماس',
        'features' => 'ویژگی‌ها',
        'settings' => 'تنظیمات سایت',
        'system' => 'سیستم',
        'tags' => 'برچسب‌ها',
        'backups' => 'پشتیبان‌گیری',
        'text_replace' => 'جایگزینی متن',
        'default' => 'عمومی',
    ];

    /** @var array<string, string> نام کلاس مدل ← موضوع */
    private const SUBJECTS = [
        'News' => 'خبر',
        'Category' => 'دسته',
        'Tag' => 'برچسب',
        'User' => 'کاربر',
        'Comment' => 'نظر',
        'Page' => 'صفحه',
        'Feature' => 'ویژگی',
        'Media' => 'رسانه',
        'Poll' => 'نظرسنجی',
        'Menu' => 'منو',
        'MenuItem' => 'آیتم منو',
        'SliderItem' => 'اسلاید',
        'Redirect' => 'ریدایرکت',
        'ContactMessage' => 'پیام تماس',
        'NewsletterSubscriber' => 'مشترک خبرنامه',
        'AdSlot' => 'جایگاه تبلیغ',
        'PriceItem' => 'قلم قیمت',
        'TextReplacementRun' => 'جایگزینی متن',
    ];

    public static function type(?string $logName): string
    {
        return self::TYPES[(string) $logName] ?? (string) $logName;
    }

    /** مثلاً «خبر #12»؛ بدون موضوع: «—» */
    public static function subject(?string $subjectType, int|string|null $subjectId): string
    {
        if ($subjectType === null || $subjectType === '') {
            return '—';
        }

        $base = class_basename($subjectType);

        return (self::SUBJECTS[$base] ?? $base).($subjectId !== null ? ' #'.$subjectId : '');
    }
}
