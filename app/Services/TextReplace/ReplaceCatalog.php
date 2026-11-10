<?php

namespace App\Services\TextReplace;

use App\Models\Category;
use App\Models\Media;
use App\Models\MenuItem;
use App\Models\News;
use App\Models\Page;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * فهرست جاهایی که ابزار «جایگزینی متن» می‌گردد: محدوده (تیک مدیر) ← منبع (مدل) ← فیلدها.
 *
 * چرا یک فهرست ثابت: فقط متن‌هایی که در سایت نمایش داده می‌شوند و از مسیر مدل ذخیره می‌شوند (پاک‌سازی، تاریخچه،
 * کش و ایندکس جستجو خودکار) در دسترس ابزارند؛ ستون‌های داخلی، آدرس‌ها و کلیدها هرگز.
 * نوع فیلد: plain (متن ساده)، html (فقط متن بیرون از تگ‌ها) و slug (فقط با گزینه‌ی نامک).
 *
 * @phpstan-type Source array{scope: string, model: class-string<Model>, label: string, name: string|null, fields: array<string, array{0: string, 1: string}>, path?: string}
 */
final class ReplaceCatalog
{
    public const LOCALES = ['fa', 'en'];

    /** @var array<string, string> محدوده ← برچسب تیک در پنل */
    public const SCOPES = [
        'news' => 'خبرها (روتیتر، تیتر، لید، متن، عنوان و توضیح سئو)',
        'pages' => 'صفحات ثابت (عنوان، متن، عنوان و توضیح سئو)',
        'categories' => 'نام دسته‌ها',
        'tags' => 'نام برچسب‌ها',
        'menus' => 'منوها (عنوان آیتم‌ها)',
        'settings' => 'متن‌های تنظیمات سایت (نام، شعار، فوتر، معرفی، نشانی)',
        'media' => 'متن جایگزین (alt) رسانه‌ها',
        'polls' => 'نظرسنجی‌ها (سؤال و گزینه‌ها)',
    ];

    /**
     * منبع ← [محدوده، مدل، فیلد نام نمایشی، فیلدها: نام ← [برچسب، نوع]، مسیر عمومی نامک].
     *
     * @var array<string, Source>
     */
    public const SOURCES = [
        'news' => ['scope' => 'news', 'model' => News::class, 'label' => 'خبر', 'name' => 'title', 'fields' => [
            'kicker' => ['روتیتر', 'plain'], 'title' => ['تیتر', 'plain'], 'lead' => ['لید', 'plain'], 'body' => ['متن', 'html'],
            'seo_title' => ['عنوان سئو', 'plain'], 'seo_description' => ['توضیح سئو', 'plain'], 'slug' => ['نامک', 'slug'],
        ]],
        'pages' => ['scope' => 'pages', 'model' => Page::class, 'label' => 'صفحه', 'name' => 'title', 'path' => 'page', 'fields' => [
            'title' => ['عنوان', 'plain'], 'body' => ['متن', 'html'],
            'seo_title' => ['عنوان سئو', 'plain'], 'seo_description' => ['توضیح سئو', 'plain'], 'slug' => ['نامک', 'slug'],
        ]],
        'categories' => ['scope' => 'categories', 'model' => Category::class, 'label' => 'دسته', 'name' => 'name', 'path' => 'category', 'fields' => [
            'name' => ['نام', 'plain'], 'slug' => ['نامک', 'slug'],
        ]],
        'tags' => ['scope' => 'tags', 'model' => Tag::class, 'label' => 'برچسب', 'name' => 'name', 'fields' => ['name' => ['نام', 'plain']]],
        'menus' => ['scope' => 'menus', 'model' => MenuItem::class, 'label' => 'آیتم منو', 'name' => 'title', 'fields' => ['title' => ['عنوان', 'plain']]],
        'media' => ['scope' => 'media', 'model' => Media::class, 'label' => 'رسانه', 'name' => null, 'fields' => ['alt' => ['متن جایگزین', 'plain']]],
        'polls' => ['scope' => 'polls', 'model' => Poll::class, 'label' => 'نظرسنجی', 'name' => 'question', 'fields' => ['question' => ['سؤال', 'plain']]],
        'poll_options' => ['scope' => 'polls', 'model' => PollOption::class, 'label' => 'گزینه‌ی نظرسنجی', 'name' => 'title', 'fields' => ['title' => ['عنوان گزینه', 'plain']]],
    ];

    /**
     * تنظیمات متنی دوزبانه ← [برچسب، سقف طول همان فرم تنظیمات].
     *
     * @var array<string, array{0: string, 1: int}>
     */
    public const SETTINGS = [
        'site_name' => ['نام سایت', 100],
        'site_tagline' => ['شعار', 200],
        'footer_text' => ['متن فوتر', 500],
        'short_intro' => ['معرفی کوتاه', 1000],
        'contact_address' => ['نشانی', 500],
    ];

    public static function itemKey(string $source, int|string $id, string $field, string $locale): string
    {
        return $source.'|'.$id.'|'.$field.'|'.$locale;
    }

    /** @return array{source: string, id: string, field: string, locale: string}|null */
    public static function parseKey(string $key): ?array
    {
        $parts = explode('|', $key);

        return count($parts) === 4 ? ['source' => $parts[0], 'id' => $parts[1], 'field' => $parts[2], 'locale' => $parts[3]] : null;
    }

    /**
     * منبع‌های محدوده‌های انتخاب‌شده (تنظیمات جداست).
     *
     * @param  list<string>  $scopes
     * @return array<string, Source>
     */
    public static function sourcesFor(array $scopes): array
    {
        return array_filter(self::SOURCES, fn (array $source): bool => in_array($source['scope'], $scopes, true));
    }

    /**
     * فیلدهای قابل جستجوی یک منبع؛ نامک فقط با گزینه‌ی جدا.
     *
     * @param  Source  $source
     * @return array<string, array{0: string, 1: string}>
     */
    public static function fieldsOf(array $source, bool $slugs): array
    {
        return array_filter($source['fields'], fn (array $field): bool => $slugs || $field[1] !== 'slug');
    }

    /**
     * نام نمایشی یک رکورد در پیش‌نمایش و گزارش.
     *
     * @param  Source  $source
     */
    public static function recordName(array $source, Model $record): string
    {
        $value = $source['name'] === null
            ? basename((string) $record->getAttribute('path'))
            : self::read($record, $source['name'], 'fa');

        return mb_strimwidth(trim(strip_tags($value)), 0, 80, '…') ?: '#'.$record->getKey();
    }

    /** متن یک زبان، بدون جایگزینی با زبان دیگر (همه‌ی منبع‌ها HasTranslations دارند) */
    public static function read(Model $record, string $field, string $locale): string
    {
        if (! method_exists($record, 'getTranslation')) {
            throw new LogicException(get_class($record).' دوزبانه نیست.');
        }

        return (string) $record->getTranslation($field, $locale, false);
    }

    /** از setTranslation مدل؛ پاک‌سازی HTML و متن ساده‌ی SanitizesTranslations همین‌جا اجرا می‌شود */
    public static function write(Model $record, string $field, string $locale, string $value): void
    {
        if (! method_exists($record, 'setTranslation')) {
            throw new LogicException(get_class($record).' دوزبانه نیست.');
        }

        $record->setTranslation($field, $locale, $value);
    }
}
