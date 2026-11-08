<?php

namespace App\Services\Site;

use App\Enums\CategoryHomeStyle;

/**
 * انتخاب سبک نمایش بلوک دسته‌ها در صفحه اصلی.
 *
 * سبک انتخابی مدیر همان می‌ماند. برای دسته‌های «خودکار» سبک‌ها به ترتیب می‌چرخند، به‌شرطی که بلوک خودکار
 * هم‌شکل بلوک قبلی یا بلوک بعدی (اگر مدیر برایش سبک گذاشته) نشود؛ پس دو بلوک پشت‌سرهم یک‌شکل نیستند.
 */
class CategoryBlockStyles
{
    /**
     * @param  list<CategoryHomeStyle|null>  $explicit  سبک انتخاب‌شده‌ی هر بلوک (null = خودکار) به ترتیب نمایش
     * @return list<CategoryHomeStyle>
     */
    public function assign(array $explicit): array
    {
        $cases = CategoryHomeStyle::cases();
        $result = [];

        foreach ($explicit as $index => $style) {
            if ($style !== null) {
                $result[$index] = $style;

                continue;
            }

            $avoid = [$result[$index - 1] ?? null, $explicit[$index + 1] ?? null];
            // شروع چرخش از جایگاه بلوک؛ اولین سبکی که با همسایه‌ها فرق دارد
            $pick = $cases[$index % count($cases)];
            foreach (array_keys($cases) as $offset) {
                $candidate = $cases[($index + $offset) % count($cases)];
                if (! in_array($candidate, $avoid, true)) {
                    $pick = $candidate;
                    break;
                }
            }

            $result[$index] = $pick;
        }

        return array_values($result);
    }
}
