<?php

namespace App\Support\Admin;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Category;
use App\Models\Revision;
use App\Models\Tag;
use App\Models\User;
use App\Services\News\RevisionRecorder;
use App\Support\PersianFormat;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * آماده‌سازی نسخه تاریخچه برای نمایش در پنل: نام فارسی فیلدها، مقدار خوانا و علامت «تغییر کرده».
 * چرا جدا از Blade: منطق نمایش یک جا و قابل تست می‌ماند و view فقط حلقه می‌زند.
 */
final class RevisionPresenter
{
    /** سقف طول متن خبر در نمایش تفاوت */
    private const BODY_PREVIEW_LENGTH = 3000;

    /** برچسب فارسی فیلدهای دوزبانه */
    private const TRANSLATED_LABELS = [
        'title' => 'تیتر',
        'kicker' => 'روتیتر',
        'lead' => 'لید',
        'body' => 'متن خبر',
        'slug' => 'نامک',
        'seo_title' => 'عنوان سئو',
        'seo_description' => 'توضیح سئو',
    ];

    /** برچسب فارسی فیلدهای تک‌مقداری */
    private const SCALAR_LABELS = [
        'status' => 'وضعیت',
        'reject_reason' => 'دلیل رد',
        'type' => 'نوع',
        'category_id' => 'دسته',
        'author_id' => 'نویسنده',
        'is_breaking' => 'خبر فوری',
        'featured_media_id' => 'تصویر اصلی',
        'published_at' => 'تاریخ انتشار',
        RevisionRecorder::TAGS_KEY => 'برچسب‌ها',
    ];

    /**
     * ردیف‌های نمایش: label، مقدار فارسی و انگلیسی (یا تک‌مقدار) و اینکه نسبت به نسخه قبل تغییر کرده یا نه.
     *
     * @return list<array{label: string, fa: string, en: string|null, changed: bool}>
     */
    public static function rows(Revision $revision): array
    {
        $data = $revision->data;
        /** @var list<string> $changed */
        $changed = is_array($data[RevisionRecorder::CHANGED_KEY] ?? null) ? $data[RevisionRecorder::CHANGED_KEY] : [];
        $rows = [];

        foreach (self::TRANSLATED_LABELS as $field => $label) {
            $values = is_array($data[$field] ?? null) ? $data[$field] : [];
            $rows[] = [
                'label' => $label,
                'fa' => self::text($field, $values['fa'] ?? null),
                'en' => self::text($field, $values['en'] ?? null),
                'changed' => in_array($field, $changed, true),
            ];
        }

        foreach (self::SCALAR_LABELS as $field => $label) {
            $rows[] = [
                'label' => $label,
                'fa' => self::scalar($field, $data[$field] ?? null),
                'en' => null,
                'changed' => in_array($field, $changed, true),
            ];
        }

        return $rows;
    }

    /**
     * برچسب فارسی فیلدهای تغییرکرده برای ستون «تغییرات» جدول؛ نسخه اول «ایجاد خبر» است.
     */
    public static function changeSummary(Revision $revision): string
    {
        $data = $revision->data;
        $changed = $data[RevisionRecorder::CHANGED_KEY] ?? null;

        if (! is_array($changed) || $changed === []) {
            return 'ایجاد خبر';
        }

        $labels = self::TRANSLATED_LABELS + self::SCALAR_LABELS;

        return implode('، ', array_map(fn (mixed $field): string => $labels[(string) $field] ?? (string) $field, $changed));
    }

    private static function text(string $field, mixed $value): string
    {
        $text = is_string($value) ? $value : '';

        if ($field === 'body') {
            $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags((string) preg_replace('/<[^>]*>/', ' ', $text))));

            return Str::limit($text, self::BODY_PREVIEW_LENGTH);
        }

        return $text;
    }

    /** نام فارسی برچسب‌های ثبت‌شده در نسخه؛ نسخه‌های قدیمی (بدون کلید) «ثبت نشده» نشان داده می‌شوند */
    private static function tagNames(mixed $ids): string
    {
        if (! is_array($ids)) {
            return 'ثبت نشده';
        }

        if ($ids === []) {
            return '—';
        }

        // یک کوئری برای همه برچسب‌های نسخه
        $names = Tag::query()->whereKey($ids)->get(['id', 'name'])
            ->map(fn (Tag $tag): string => $tag->getTranslation('name', 'fa'))
            ->all();

        $missing = count($ids) - count($names);

        return implode('، ', $names).($missing > 0 ? ' (+'.PersianFormat::number($missing).' برچسب حذف‌شده)' : '');
    }

    private static function scalar(string $field, mixed $value): string
    {
        if ($field === RevisionRecorder::TAGS_KEY) {
            return self::tagNames($value);
        }

        if ($value === null || $value === '') {
            return '—';
        }

        return match ($field) {
            'status' => NewsStatus::tryFrom((string) $value)?->label() ?? (string) $value,
            'type' => NewsType::tryFrom((string) $value)?->label() ?? (string) $value,
            'is_breaking' => $value ? 'بله' : 'خیر',
            'featured_media_id' => 'دارد',
            'category_id' => Category::withTrashed()->find((int) $value)?->getTranslation('name', 'fa') ?? '—',
            'author_id' => User::query()->find((int) $value)->name ?? '—',
            'published_at' => PersianFormat::dateTime(Carbon::parse((string) $value)),
            default => (string) $value,
        };
    }
}
