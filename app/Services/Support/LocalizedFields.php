<?php

namespace App\Services\Support;

use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Page;
use App\Models\Poll;
use App\Models\PollOption;
use App\Services\AdminActionException;
use App\Support\Slug;
use Closure;

/**
 * ابزار مشترک فیلدهای دوزبانه (fa و en) برای سرویس‌های پنل: پاک‌سازی ورودی، ساخت نامک یکتا و جایگزینی ترجمه‌ها.
 */
final class LocalizedFields
{
    public const LOCALES = ['fa', 'en'];

    /**
     * فقط زبان‌های شناخته‌شده با مقدار غیرخالی.
     * چرا حذف مقدار خالی: «en: null» در JSON ستون مجازی slug_en را رشته 'null' می‌کند و یکتایی را خراب می‌کند.
     *
     * @return array<string, string>
     */
    public static function clean(mixed $value): array
    {
        $clean = [];

        foreach (self::LOCALES as $locale) {
            $text = is_array($value) && is_string($value[$locale] ?? null) ? trim($value[$locale]) : '';

            if ($text !== '') {
                $clean[$locale] = $text;
            }
        }

        return $clean;
    }

    /**
     * نامک هر زبان: دستی (نرمال‌شده) یا خودکار از عنوان. نامک دستیِ تکراری خطا است، خودکارِ تکراری پسوند عددی می‌گیرد.
     *
     * @param  array<string, string>  $titles  عنوان هر زبان
     * @param  array<string, string>  $typed  نامک واردشده‌ی هر زبان
     * @param  Closure(string, string): bool  $exists  آیا این نامک در این زبان قبلاً استفاده شده؟ (زبان، نامک)
     * @return array<string, string>
     *
     * @throws AdminActionException
     */
    public static function resolveSlugs(array $titles, array $typed, Closure $exists, string $duplicateMessage): array
    {
        $slugs = [];

        foreach (self::LOCALES as $locale) {
            if (! isset($titles[$locale])) {
                continue;
            }

            $normalize = fn (string $text): string => $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
            $taken = fn (string $candidate): bool => $exists($locale, $candidate);

            $manual = isset($typed[$locale]) ? $normalize($typed[$locale]) : '';

            if ($manual !== '') {
                if ($taken($manual)) {
                    throw new AdminActionException($duplicateMessage);
                }
                $slugs[$locale] = $manual;

                continue;
            }

            $generated = Slug::unique($normalize($titles[$locale]), $taken);
            if ($generated === '') {
                throw new AdminActionException('از روی این عنوان نامک ساخته نشد؛ نامک را دستی بنویسید.');
            }
            $slugs[$locale] = $generated;
        }

        return $slugs;
    }

    /**
     * جایگزینی کامل ترجمه‌های یک فیلد (setTranslations فقط ادغام می‌کند و زبان حذف‌شده می‌ماند).
     *
     * @param  Page|MenuItem|Menu|Poll|PollOption  $model  مدل دوزبانه‌ای که از HasTranslations استفاده می‌کند
     * @param  array<string, string>  $translations
     */
    public static function replace(Page|MenuItem|Menu|Poll|PollOption $model, string $field, array $translations): void
    {
        foreach (array_keys($model->getTranslations($field)) as $locale) {
            if (! isset($translations[$locale])) {
                $model->forgetTranslation($field, $locale);
            }
        }

        $model->setTranslations($field, $translations);
    }
}
