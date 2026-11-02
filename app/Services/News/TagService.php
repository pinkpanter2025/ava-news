<?php

namespace App\Services\News;

use App\Models\Tag;
use App\Support\Slug;

/** ساخت برچسب تازه از فرم خبر (ساخت درجا کنار انتخاب برچسب‌ها) */
class TagService
{
    /**
     * @param  array<string, mixed>  $data  name (fa/en) و slug اختیاری
     */
    public function create(array $data): Tag
    {
        $name = [];
        foreach (['fa', 'en'] as $locale) {
            $value = is_array($data['name'] ?? null) && is_string($data['name'][$locale] ?? null) ? trim($data['name'][$locale]) : '';
            if ($value !== '') {
                $name[$locale] = $value;
            }
        }

        $typedSlug = is_string($data['slug'] ?? null) ? Slug::persian($data['slug']) : '';
        $generated = Slug::persian($name['fa'] ?? ($name['en'] ?? ''));
        // نام فقط علامت نگارشی بود: نامک ثابت و بعد پسوند عددی
        $base = $typedSlug !== '' ? $typedSlug : ($generated !== '' ? $generated : 'tag');

        // نامک برچسب‌ها یک ستون ساده یکتاست؛ نام تکراری با پسوند عددی تفکیک می‌شود
        $slug = Slug::unique($base, fn (string $candidate): bool => Tag::query()->where('slug', $candidate)->exists());

        return Tag::create(['name' => $name, 'slug' => $slug]);
    }
}
