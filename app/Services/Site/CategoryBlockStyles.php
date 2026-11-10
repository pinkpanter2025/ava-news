<?php

namespace App\Services\Site;

use App\Enums\CategoryHomeStyle;

/**
 * انتخاب سبک نمایش بلوک دسته‌ها در صفحه اصلی.
 *
 * سبک انتخابی مدیر همان می‌ماند و اولویت دارد. بلوک‌های «خودکار» یکی در میان فقط دو سبک دارند:
 * سبک ۱ («سیاست»: خبر شاخص + فهرست) و سبک «اقتصاد» (خبر بزرگ + دو کارت بلند، همان سبکی که اقتصاد پیش از
 * اصلاحات فاز ۶ داشت و مدیر پروژه برگرداندنش را خواست) به ترتیب جایگاه بلوک
 * (سیاست ۱، اقتصاد ۲، بین‌الملل ۱ و …). اگر بلوک کناری را مدیر دستی همان سبک کرده باشد، برای جلوگیری از دو بلوک
 * هم‌شکل پشت‌سرهم، سبک دیگر به بلوک خودکار می‌رسد.
 */
class CategoryBlockStyles
{
    /** دو سبک چرخش خودکار؛ برای عوض کردن ظاهر خودکار فقط همین دو مورد تغییر کند */
    public const AUTO_CYCLE = [CategoryHomeStyle::FeaturedList, CategoryHomeStyle::HeroCards];

    /**
     * @param  list<CategoryHomeStyle|null>  $explicit  سبک انتخاب‌شده‌ی هر بلوک (null = خودکار) به ترتیب نمایش
     * @return list<CategoryHomeStyle>
     */
    public function assign(array $explicit): array
    {
        $result = [];

        foreach ($explicit as $index => $style) {
            if ($style !== null) {
                $result[$index] = $style;

                continue;
            }

            $pick = self::AUTO_CYCLE[$index % count(self::AUTO_CYCLE)];
            $neighbours = [$result[$index - 1] ?? null, $explicit[$index + 1] ?? null];
            if (in_array($pick, $neighbours, true)) {
                $pick = self::AUTO_CYCLE[($index + 1) % count(self::AUTO_CYCLE)];
            }

            $result[$index] = $pick;
        }

        return array_values($result);
    }
}
