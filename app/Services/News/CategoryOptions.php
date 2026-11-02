<?php

namespace App\Services\News;

use App\Models\Category;

/**
 * گزینه‌های درختی دسته برای انتخاب در فرم و فیلتر خبر.
 * چرا یک کوئری برای کل درخت: دسته‌ها کم‌اند و بارگذاری یک‌جا از N+1 (کوئری برای هر والد) جلوگیری می‌کند.
 */
class CategoryOptions
{
    /** سقف عمق درخت؛ پشتوانه‌ای در برابر حلقه اشتباه در داده (والد خودش یا دور بسته) */
    private const MAX_DEPTH = 8;

    /**
     * فقط دسته‌های فعال، به ترتیب درخت (والد و بعد فرزندانش) با برچسب «والد / فرزند».
     * دسته فعلی خبر حتی اگر بعداً غیرفعال شده باشد در فهرست می‌ماند تا فرم خالی نشان داده نشود.
     *
     * @param  int|null  $alwaysIncludeId  دسته‌ای که باید حتماً در فهرست باشد
     * @return array<int, string> شناسه دسته => برچسب سلسله‌مراتبی
     */
    public function forSelect(?int $alwaysIncludeId = null): array
    {
        $categories = Category::query()
            ->select(['id', 'name', 'parent_id', 'is_active', 'sort_order'])
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        /** @var array<int, list<Category>> $byParent دسته‌ها به تفکیک شناسه والد (۰ = ریشه) */
        $byParent = [];
        foreach ($categories as $category) {
            $byParent[(int) $category->parent_id][] = $category;
        }

        $options = [];

        $this->walk($byParent, 0, '', 0, $alwaysIncludeId, true, $options);

        return $options;
    }

    /**
     * پیمایش عمقی درخت.
     * چرا پرچم «والدها فعال‌اند»: زیردسته‌ی یک والد غیرفعال در سایت دیده نمی‌شود (Category::scopePubliclyVisible)،
     * پس برای خبر جدید هم قابل انتخاب نیست؛ ستون is_active خود زیردسته دست نمی‌خورد.
     *
     * @param  array<int, list<Category>>  $byParent
     * @param  array<int, string>  $options
     */
    private function walk(array $byParent, int $parentId, string $prefix, int $depth, ?int $includeId, bool $ancestorsActive, array &$options): void
    {
        if ($depth >= self::MAX_DEPTH) {
            return;
        }

        foreach ($byParent[$parentId] ?? [] as $category) {
            $label = $prefix.$category->getTranslation('name', 'fa');
            $isVisible = $ancestorsActive && $category->is_active;

            if ($isVisible || $category->getKey() === $includeId) {
                $options[(int) $category->getKey()] = $label;
            }

            $this->walk($byParent, (int) $category->getKey(), $label.' / ', $depth + 1, $includeId, $isVisible, $options);
        }
    }
}
