<?php

namespace App\Services\News;

use App\Models\Tag;
use App\Services\AdminActionException;
use App\Support\Slug;

/**
 * ساخت و ویرایش برچسب (فرم خبر و مدیریت برچسب‌ها).
 *
 * ساختار نامک: ستون slug (رشته‌ی یکتا) همیشه از نام فارسی ساخته می‌شود و slug_en اختیاری است (فقط وقتی نام انگلیسی هست).
 * نامک تکراری (خودکار یا دستی) با پسوند عددی تفکیک می‌شود.
 */
class TagService
{
    /**
     * @param  array<string, mixed>  $data  name (fa/en)، slug و slug_en اختیاری
     *
     * @throws AdminActionException
     */
    public function create(array $data): Tag
    {
        $tag = new Tag;
        $this->fillTag($tag, $data);
        $tag->save();

        return $tag;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    public function update(Tag $tag, array $data): Tag
    {
        $this->fillTag($tag, $data);
        $tag->save();

        return $tag;
    }

    /**
     * حذف برچسب؛ برچسب دارای خبر رد می‌شود (راهش ادغام است).
     *
     * @throws AdminActionException
     */
    public function delete(Tag $tag): void
    {
        $reason = $tag->deletionBlockReason();

        if ($reason !== null) {
            throw new AdminActionException($reason);
        }

        if (! $tag->delete()) {
            throw new AdminActionException('حذف برچسب انجام نشد.');
        }
    }

    /**
     * حذف گروهی؛ هر برچسب جدا بررسی می‌شود و برچسب دارای خبر بقیه را متوقف نمی‌کند.
     *
     * @param  iterable<Tag>  $tags
     * @return array{deleted: int, failed: list<array{name: string, reason: string}>}
     */
    public function deleteMany(iterable $tags): array
    {
        $result = ['deleted' => 0, 'failed' => []];

        foreach ($tags as $tag) {
            try {
                $this->delete($tag);
                $result['deleted']++;
            } catch (AdminActionException $exception) {
                $result['failed'][] = ['name' => $tag->getTranslation('name', 'fa'), 'reason' => $exception->getMessage()];
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function fillTag(Tag $tag, array $data): void
    {
        $name = $this->cleanName($data['name'] ?? []);
        if (! isset($name['fa'])) {
            throw new AdminActionException('نام فارسی برچسب الزامی است.');
        }

        $ignoreId = $tag->exists ? (int) $tag->getKey() : null;

        // ترجمه‌ی حذف‌شده (مثلاً نام انگلیسی پاک‌شده) باید از مدل هم برداشته شود
        foreach (array_keys($tag->getTranslations('name')) as $locale) {
            if (! isset($name[$locale])) {
                $tag->forgetTranslation('name', $locale);
            }
        }
        $tag->setTranslations('name', $name);

        $tag->slug = $this->resolveSlug($data['slug'] ?? null, $name['fa'], 'persian', 'tag', 'slug', $ignoreId);
        $tag->slug_en = isset($name['en'])
            ? $this->resolveSlug($data['slug_en'] ?? null, $name['en'], 'english', '', 'slug_en', $ignoreId)
            : null;
    }

    /**
     * نامک دستی (نرمال‌شده) یا خودکار از نام؛ هر دو در صورت تکراری بودن پسوند عددی می‌گیرند.
     *
     * @param  'persian'|'english'  $kind
     *
     * @throws AdminActionException
     */
    private function resolveSlug(mixed $typed, string $name, string $kind, string $fallback, string $column, ?int $ignoreId): string
    {
        $normalize = fn (string $text): string => $kind === 'persian' ? Slug::persian($text) : Slug::english($text);
        $exists = fn (string $candidate): bool => Tag::query()
            ->where($column, $candidate)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        // نامک دستیِ تکراری هم پسوند عددی می‌گیرد (رفتار قبلی ساخت درجا در فرم خبر)؛ پیام خطای تکراری را فرم‌ها پیش از ذخیره نشان می‌دهند
        $manual = is_string($typed) ? $normalize($typed) : '';
        if ($manual !== '') {
            return Slug::unique($manual, $exists);
        }

        $generated = $normalize($name);
        // نام فقط علامت نگارشی بود: نامک ثابت (فارسی) یا خطا (انگلیسی که نمی‌شود حدس زد) و بعد پسوند عددی
        if ($generated === '') {
            if ($fallback === '') {
                throw new AdminActionException('از روی نام انگلیسی نامک ساخته نشد؛ نامک را دستی بنویسید.');
            }
            $generated = $fallback;
        }

        return Slug::unique($generated, $exists);
    }

    /** پیام یکسان خطای نامک تکراری (فرم و سرور) */
    public static function duplicateSlugMessage(): string
    {
        return 'این نامک قبلاً برای برچسب دیگری استفاده شده است.';
    }

    /**
     * @return array<string, string>
     */
    private function cleanName(mixed $value): array
    {
        $name = [];

        foreach (['fa', 'en'] as $locale) {
            $text = is_array($value) && is_string($value[$locale] ?? null) ? trim($value[$locale]) : '';
            if ($text !== '') {
                $name[$locale] = $text;
            }
        }

        return $name;
    }
}
