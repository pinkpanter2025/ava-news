<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Menu;
use App\Models\Page;
use Illuminate\Database\Seeder;

/** منوهای هدر و فوتر (فوتر: ستون دسته‌بندی‌ها و ستون لینک‌های سریع) */
class MenuSeeder extends Seeder
{
    public function run(): void
    {
        $header = Menu::firstOrCreate(['location' => 'header'], ['title' => ['fa' => 'منوی سربرگ', 'en' => 'Header Menu']]);
        $footer = Menu::firstOrCreate(['location' => 'footer'], ['title' => ['fa' => 'لینک‌های سریع', 'en' => 'Quick Links']]);
        $footerCategories = Menu::firstOrCreate(['location' => 'footer_categories'], ['title' => ['fa' => 'دسته‌بندی‌ها', 'en' => 'Categories']]);

        // آیتم‌ها فقط هنگام ساخت اولیه منو ساخته می‌شوند تا تغییر نام/حذف/ترتیب مدیر برنگردد
        if ($header->wasRecentlyCreated) {
            $this->createItems($header, [
                ['خانه', 'Home', '/'],
                ['سیاست', 'Politics', $this->category('سیاست')],
                ['اقتصاد', 'Economy', $this->category('اقتصاد')],
                ['بین‌الملل', 'International', $this->category('بین-الملل')],
                ['چندرسانه‌ای', 'Multimedia', '/multimedia'],
                ['آرشیو', 'Archive', '/archive'],
            ]);
        }

        if ($footerCategories->wasRecentlyCreated) {
            $this->createItems($footerCategories, [
                ['سیاست', 'Politics', $this->category('سیاست')],
                ['اقتصاد', 'Economy', $this->category('اقتصاد')],
                ['بین‌الملل', 'International', $this->category('بین-الملل')],
                ['چندرسانه‌ای', 'Multimedia', '/multimedia'],
            ]);
        }

        if ($footer->wasRecentlyCreated) {
            $this->createItems($footer, [
                ['درباره ما', 'About Us', $this->page('درباره-ما')],
                ['تماس با ما', 'Contact Us', $this->page('تماس-با-ما')],
                ['آرشیو', 'Archive', '/archive'],
                ['خبرنامه', 'Newsletter', '/newsletter'],
            ]);
        }
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string|Category|Page|null}>  $items  [فارسی، انگلیسی، مسیر یا مدل]
     */
    private function createItems(Menu $menu, array $items): void
    {
        foreach ($items as $index => [$titleFa, $titleEn, $target]) {
            if ($target === null) {
                continue; // مدل مقصد وجود ندارد؛ آیتم بدون مقصد ساخته نمی‌شود
            }

            $isUrl = is_string($target);

            $menu->items()->create([
                'title' => ['fa' => $titleFa, 'en' => $titleEn],
                'url' => $isUrl ? $target : null,
                'linkable_type' => $isUrl ? null : $target::class,
                'linkable_id' => $isUrl ? null : $target->getKey(),
                'sort_order' => $index + 1,
            ]);
        }
    }

    private function category(string $slugFa): ?Category
    {
        return Category::withTrashed()->where('slug_fa', $slugFa)->first();
    }

    private function page(string $slugFa): ?Page
    {
        return Page::withTrashed()->where('slug_fa', $slugFa)->first();
    }
}
