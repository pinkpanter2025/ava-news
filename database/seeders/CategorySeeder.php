<?php

namespace Database\Seeders;

use App\Models\Category;
use Illuminate\Database\Seeder;

/** دسته‌ها و زیردسته‌های اولیه */
class CategorySeeder extends Seeder
{
    /**
     * هر ردیف: [نام فارسی، نام انگلیسی، slug فارسی، slug انگلیسی].
     * زیردسته‌ها وضعیت فعال/غیرفعال والد را به ارث می‌برند.
     *
     * @return list<array{active: bool, root: list<string>, children: list<list<string>>}>
     */
    private function tree(): array
    {
        return [
            ['active' => true, 'root' => ['سیاست', 'Politics', 'سیاست', 'politics'], 'children' => [
                ['سیاست داخلی', 'Domestic Politics', 'سیاست-داخلی', 'domestic-politics'],
                ['سیاست خارجی', 'Foreign Policy', 'سیاست-خارجی', 'foreign-policy'],
                ['دیپلماسی', 'Diplomacy', 'دیپلماسی', 'diplomacy'],
                ['انتخابات', 'Elections', 'انتخابات', 'elections'],
            ]],
            ['active' => true, 'root' => ['اقتصاد', 'Economy', 'اقتصاد', 'economy'], 'children' => [
                ['بازار ارز', 'Currency Market', 'بازار-ارز', 'currency-market'],
                ['بورس', 'Stock Market', 'بورس', 'stock-market'],
                ['انرژی', 'Energy', 'انرژی', 'energy'],
                ['کسب‌وکار', 'Business', 'کسب-و-کار', 'business'],
                ['اقتصاد جهانی', 'Global Economy', 'اقتصاد-جهانی', 'global-economy'],
            ]],
            ['active' => true, 'root' => ['بین‌الملل', 'International', 'بین-الملل', 'international'], 'children' => [
                ['آمریکا', 'United States', 'آمریکا', 'united-states'],
                ['اروپا', 'Europe', 'اروپا', 'europe'],
                ['خاورمیانه', 'Middle East', 'خاورمیانه', 'middle-east'],
                ['آسیا', 'Asia', 'آسیا', 'asia'],
            ]],
            ['active' => false, 'root' => ['جامعه', 'Society', 'جامعه', 'society'], 'children' => [
                ['آموزش', 'Education', 'آموزش', 'education'],
                ['سلامت', 'Health', 'سلامت', 'health'],
                ['حقوقی', 'Legal', 'حقوقی', 'legal'],
                ['شهری', 'Urban', 'شهری', 'urban'],
            ]],
            ['active' => false, 'root' => ['فرهنگ و هنر', 'Culture & Arts', 'فرهنگ-و-هنر', 'culture-and-arts'], 'children' => [
                ['سینما', 'Cinema', 'سینما', 'cinema'],
                ['کتاب', 'Books', 'کتاب', 'books'],
                ['موسیقی', 'Music', 'موسیقی', 'music'],
                ['رسانه', 'Media', 'رسانه', 'media'],
            ]],
            ['active' => false, 'root' => ['تحلیل', 'Analysis', 'تحلیل', 'analysis'], 'children' => [
                ['تحلیل سیاسی', 'Political Analysis', 'تحلیل-سیاسی', 'political-analysis'],
                ['تحلیل اقتصادی', 'Economic Analysis', 'تحلیل-اقتصادی', 'economic-analysis'],
                ['یادداشت', 'Opinion', 'یادداشت', 'opinion'],
                ['پرونده ویژه', 'Special Reports', 'پرونده-ویژه', 'special-reports'],
            ]],
        ];
    }

    public function run(): void
    {
        foreach ($this->tree() as $index => $group) {
            $parent = $this->firstOrCreateCategory($group['root'], null, $group['active'], $index + 1);

            foreach ($group['children'] as $childIndex => $child) {
                $this->firstOrCreateCategory($child, $parent->id, $group['active'], $childIndex + 1);
            }
        }
    }

    /**
     * کلید یکتا ستون مجازی slug_fa است نه json خام.
     * withTrashed: دسته‌ای که مدیر حذف نرم کرده دوباره ساخته نشود (و به یکتایی نخورد).
     *
     * @param  list<string>  $row  [نام فارسی، نام انگلیسی، slug فارسی، slug انگلیسی]
     */
    private function firstOrCreateCategory(array $row, ?int $parentId, bool $isActive, int $sortOrder): Category
    {
        [$nameFa, $nameEn, $slugFa, $slugEn] = $row;

        // نامک فارسی یا انگلیسی: اگر مدیر یکی از آن‌ها را در پنل عوض کرده باشد، دسته‌ی موجود دوباره ساخته نمی‌شود (یکتایی هر دو ستون)
        return Category::withTrashed()->where(fn ($query) => $query->where('slug_fa', $slugFa)->orWhere('slug_en', $slugEn))->first()
            ?? Category::create([
                'name' => ['fa' => $nameFa, 'en' => $nameEn],
                'slug' => ['fa' => $slugFa, 'en' => $slugEn],
                'parent_id' => $parentId,
                'is_active' => $isActive,
                'sort_order' => $sortOrder,
            ]);
    }
}
