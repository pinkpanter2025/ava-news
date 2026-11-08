<?php

namespace App\Services\Categories;

use App\Enums\CategoryHomeStyle;
use App\Models\Category;
use App\Services\AdminActionException;
use App\Services\Support\SiblingOrder;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * همه قواعد ساخت، ویرایش، حذف و ترتیب دسته‌ها.
 *
 * چرا یک سرویس مرکزی: فرم پنل، دکمه‌ها و عملیات گروهی همه از اینجا می‌گذرند تا قواعد
 * (عمق درخت، نامک یکتا، قفل حذف) با دستکاری درخواست Livewire دور زده نشود.
 * همه تغییرات با save()/delete() روی خود مدل است تا observer کش سایت اجرا شود.
 */
class CategoryService
{
    /**
     * بیشترین عمق درخت: دسته اصلی + زیردسته (دو سطح).
     * چرا دو سطح: منوی خبری فقط همین‌قدر نیاز دارد و عمق ثابت، حلقه و درخت‌های پیچیده را غیرممکن
     * و scope عمومی «والد غیرفعال، زیردسته را پنهان می‌کند» را با یک بررسی ساده ممکن می‌کند.
     */
    public const MAX_DEPTH = 2;

    private const LOCALES = ['fa', 'en'];

    /**
     * @param  array<string, mixed>  $data  name/slug (fa,en)، parent_id، is_active
     *
     * @throws AdminActionException
     */
    public function create(array $data): Category
    {
        return DB::transaction(function () use ($data): Category {
            $category = new Category;
            $values = $this->prepare($data, $category);

            $this->fillCategory($category, $values);
            // دسته تازه آخر فهرست می‌رود؛ دبیر بعداً با کشیدن و رها کردن جابه‌جا می‌کند
            $category->sort_order = $this->nextSortOrder();
            $category->save();

            return $category;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    public function update(Category $category, array $data): Category
    {
        return DB::transaction(function () use ($category, $data): Category {
            $this->fillCategory($category, $this->prepare($data, $category));
            $category->save();

            return $category;
        });
    }

    /** روشن/خاموش کردن دسته؛ ستون زیردسته‌ها عمداً دست نمی‌خورد (scope عمومی والد را هم در نظر می‌گیرد) */
    public function setActive(Category $category, bool $active): Category
    {
        $category->is_active = $active;
        $category->save();

        return $category;
    }

    /**
     * حذف نرم یک دسته؛ دسته‌ی دارای خبر (حتی حذف‌شده) یا زیردسته رد می‌شود.
     *
     * @throws AdminActionException
     */
    public function delete(Category $category): void
    {
        $this->assertDeletable($category, permanent: false);

        if (! $category->delete()) {
            throw new AdminActionException('حذف دسته انجام نشد.');
        }
    }

    /**
     * حذف دائمی (فقط مدیر کل؛ دسترسی را policy کنترل می‌کند).
     *
     * @throws AdminActionException
     */
    public function forceDelete(Category $category): void
    {
        $this->assertDeletable($category, permanent: true);

        if (! $category->forceDelete()) {
            throw new AdminActionException('حذف دائمی دسته انجام نشد.');
        }
    }

    /**
     * حذف گروهی: هر دسته جدا بررسی می‌شود و دسته‌ی ممنوع بقیه را متوقف نمی‌کند.
     *
     * @param  iterable<Category>  $categories
     * @return array{deleted: int, failed: list<array{name: string, reason: string}>}
     */
    public function deleteMany(iterable $categories, bool $permanent = false): array
    {
        $result = ['deleted' => 0, 'failed' => []];

        foreach ($categories as $category) {
            try {
                $permanent ? $this->forceDelete($category) : $this->delete($category);
                $result['deleted']++;
            } catch (AdminActionException $exception) {
                $result['failed'][] = ['name' => $category->getTranslation('name', 'fa'), 'reason' => $exception->getMessage()];
            }
        }

        return $result;
    }

    /**
     * یک دسته را در میان هم‌والدهایش یک جا بالا یا پایین می‌برد (دسته اصلی فقط بین دسته‌های اصلی،
     * زیردسته فقط زیر والد خودش). ترتیب سراسری Filament عمداً استفاده نمی‌شود؛ ببینید SiblingOrder.
     *
     * @return bool false اگر دسته از قبل اول یا آخر گروهش است
     *
     * @throws AdminActionException
     */
    public function move(Category $category, string $direction): bool
    {
        return DB::transaction(fn (): bool => SiblingOrder::move($this->siblingsOf($category->parent_id), $category, $direction));
    }

    /**
     * ترتیب کامل زیرمجموعه‌ی یک والد (null = دسته‌های اصلی) را اعمال می‌کند.
     * فهرست باید دقیقاً همه‌ی هم‌والدها باشد؛ شناسه‌ی دسته‌ی والد یا گروه دیگر رد می‌شود.
     *
     * @param  list<int|string>  $orderedIds
     *
     * @throws AdminActionException
     */
    public function reorderWithinParent(?int $parentId, array $orderedIds): void
    {
        DB::transaction(fn () => SiblingOrder::apply($this->siblingsOf($parentId), $orderedIds));
    }

    /**
     * هم‌والدهای یک گروه (حذف‌نشده‌ها).
     *
     * @return Builder<Category>
     */
    private function siblingsOf(?int $parentId): Builder
    {
        return Category::query()->where('parent_id', $parentId);
    }

    /**
     * گزینه‌های انتخاب والد: فقط دسته‌های اصلی، به‌جز خود دسته در حال ویرایش.
     *
     * @return array<int, string>
     */
    public function parentOptions(?Category $except = null): array
    {
        $options = [];

        $roots = Category::query()
            ->whereNull('parent_id')
            ->when($except?->exists, fn ($query) => $query->whereKeyNot($except?->getKey()))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'is_active']);

        foreach ($roots as $root) {
            $options[(int) $root->getKey()] = $root->getTranslation('name', 'fa').($root->is_active ? '' : ' (غیرفعال)');
        }

        return $options;
    }

    /** پیام یکسان خطای نامک تکراری (فرم و سرور) */
    public static function duplicateSlugMessage(): string
    {
        return 'این نامک قبلاً برای دسته دیگری استفاده شده است (ممکن است دسته حذف‌شده باشد). نامک دیگری بنویسید.';
    }

    /** آیا نامک برای دسته‌ی دیگری (حتی حذف‌شده) هست؟ ردیف حذف نرم هم نامک را اشغال می‌کند */
    public static function slugExists(string $locale, string $slug, ?int $ignoreId = null): bool
    {
        $column = $locale === 'en' ? 'slug_en' : 'slug_fa';

        return Category::withTrashed()
            ->where($column, $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * @throws AdminActionException
     */
    private function assertDeletable(Category $category, bool $permanent): void
    {
        $reason = $category->deletionBlockReason($permanent);

        if ($reason !== null) {
            throw new AdminActionException($reason);
        }
    }

    /**
     * داده فرم را به مقدارهای تمیز و معتبر تبدیل می‌کند.
     *
     * @param  array<string, mixed>  $data
     * @return array{name: array<string, string>, slug: array<string, string>, parent_id: int|null, is_active: bool, home_style: CategoryHomeStyle|null}
     *
     * @throws AdminActionException
     */
    private function prepare(array $data, Category $category): array
    {
        $names = $this->cleanLocales($data['name'] ?? []);

        if (! isset($names['fa'])) {
            throw new AdminActionException('نام فارسی دسته الزامی است.');
        }

        return [
            'name' => $names,
            'slug' => $this->resolveSlugs($names, $this->cleanLocales($data['slug'] ?? []), $category),
            'parent_id' => $this->resolveParentId($data['parent_id'] ?? null, $category),
            'is_active' => (bool) ($data['is_active'] ?? true),
            // فقط مقدار شناخته‌شده؛ خالی یا ناشناخته یعنی خودکار
            'home_style' => CategoryHomeStyle::tryFrom((string) ($data['home_style'] ?? '')),
        ];
    }

    /**
     * فقط زبان‌های شناخته‌شده با مقدار غیرخالی.
     * چرا حذف مقدار خالی: «en: null» در JSON ستون مجازی slug_en را رشته 'null' می‌کند و یکتایی را خراب می‌کند.
     *
     * @return array<string, string>
     */
    private function cleanLocales(mixed $value): array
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
     * نامک هر زبان: دستی (نرمال‌شده) یا خودکار از نام. نامک دستیِ تکراری خطا است، خودکارِ تکراری پسوند عددی می‌گیرد.
     *
     * @param  array<string, string>  $names
     * @param  array<string, string>  $typed
     * @return array<string, string>
     *
     * @throws AdminActionException
     */
    private function resolveSlugs(array $names, array $typed, Category $category): array
    {
        $slugs = [];
        $ignoreId = $category->exists ? (int) $category->getKey() : null;

        foreach (self::LOCALES as $locale) {
            if (! isset($names[$locale])) {
                continue;
            }

            $normalize = fn (string $text): string => $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
            $exists = fn (string $candidate): bool => self::slugExists($locale, $candidate, $ignoreId);

            $manual = isset($typed[$locale]) ? $normalize($typed[$locale]) : '';

            if ($manual !== '') {
                if ($exists($manual)) {
                    throw new AdminActionException(self::duplicateSlugMessage());
                }
                $slugs[$locale] = $manual;

                continue;
            }

            $generated = Slug::unique($normalize($names[$locale]), $exists);
            if ($generated === '') {
                throw new AdminActionException('از روی این نام نامک ساخته نشد؛ نامک را دستی بنویسید.');
            }
            $slugs[$locale] = $generated;
        }

        return $slugs;
    }

    /**
     * والد باید یک دسته اصلی باشد و دسته نمی‌تواند والد خودش باشد؛ دسته‌ای که زیردسته دارد هم نمی‌تواند زیردسته شود.
     * این دو قاعده با هم عمق دو سطح را تضمین می‌کنند و حلقه (والد = خودش یا فرزندش) را غیرممکن می‌کنند.
     * والد فعلی که تغییر نکرده دوباره بررسی نمی‌شود (مثلاً والد بعداً غیرفعال شده باشد، ویرایش نام نباید خطا بدهد).
     *
     * @throws AdminActionException
     */
    private function resolveParentId(mixed $parentId, Category $category): ?int
    {
        $id = is_numeric($parentId) && (int) $parentId > 0 ? (int) $parentId : null;

        if ($id === null) {
            return null;
        }

        if ($category->exists && $category->getKey() === $id) {
            throw new AdminActionException('یک دسته نمی‌تواند والد خودش باشد.');
        }

        if ($category->exists && $category->parent_id === $id) {
            return $id;
        }

        $parent = Category::query()->find($id, ['id', 'parent_id']);
        if ($parent === null) {
            throw new AdminActionException('دسته والد انتخاب‌شده معتبر نیست.');
        }

        if ($parent->parent_id !== null) {
            throw new AdminActionException('حداکثر عمق دسته‌ها دو سطح است؛ زیردسته نمی‌تواند والد دسته دیگری باشد.');
        }

        if ($category->exists && $category->children()->withTrashed()->exists()) {
            throw new AdminActionException('این دسته زیردسته دارد، پس نمی‌تواند زیردسته‌ی دسته دیگری شود.');
        }

        return $id;
    }

    /**
     * @param  array{name: array<string, string>, slug: array<string, string>, parent_id: int|null, is_active: bool, home_style: CategoryHomeStyle|null}  $values
     */
    private function fillCategory(Category $category, array $values): void
    {
        $this->replaceTranslations($category, 'name', $values['name']);
        $this->replaceTranslations($category, 'slug', $values['slug']);
        $category->parent_id = $values['parent_id'];
        $category->is_active = $values['is_active'];
        $category->home_style = $values['home_style'];
    }

    /**
     * جایگزینی کامل ترجمه‌ها (setTranslations فقط ادغام می‌کند و زبان حذف‌شده را نگه می‌داشت).
     *
     * @param  array<string, string>  $translations
     */
    private function replaceTranslations(Category $model, string $field, array $translations): void
    {
        foreach (array_keys($model->getTranslations($field)) as $locale) {
            if (! isset($translations[$locale])) {
                $model->forgetTranslation($field, $locale);
            }
        }

        $model->setTranslations($field, $translations);
    }

    private function nextSortOrder(): int
    {
        return (int) Category::withTrashed()->max('sort_order') + 1;
    }
}
