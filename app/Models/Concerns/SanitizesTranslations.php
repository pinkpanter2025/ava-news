<?php

namespace App\Models\Concerns;

use App\Services\Content\ContentSanitizer;
use Spatie\Translatable\HasTranslations;

/**
 * پاک‌سازی فیلدهای دوزبانه هنگام ذخیره (دفاع در برابر XSS ذخیره‌شده).
 *
 * چرا در مدل: هر مسیر ذخیره (فرم پنل، خط تولید خودکار، seeder، کنسول) از setTranslation می‌گذرد،
 * پس هیچ مسیری نمی‌تواند HTML ناامن را وارد دیتابیس کند. مدل باید دو فهرست را تعریف کند:
 * فیلدهای HTML ویرایشگر (لیست سفید) و فیلدهای متن ساده (همه تگ‌ها حذف).
 */
trait SanitizesTranslations
{
    // setTranslation اصلی spatie با نام دیگر نگه داشته می‌شود تا در override پایین صدا زده شود
    use HasTranslations {
        setTranslation as protected setTranslationWithoutSanitizing;
    }

    /** @return list<string> فیلدهای HTML ویرایشگر */
    abstract protected function htmlTranslatableFields(): array;

    /** @return list<string> فیلدهای متن ساده */
    abstract protected function plainTextTranslatableFields(): array;

    /**
     * ذخیره ترجمه با پاک‌سازی متن.
     * چرا override همین متد: setAttribute و setTranslations ترجمه spatie هر دو آخرش اینجا می‌رسند.
     */
    public function setTranslation(string $key, string $locale, mixed $value): static
    {
        if (is_string($value)) {
            $sanitizer = app(ContentSanitizer::class);

            if (in_array($key, $this->htmlTranslatableFields(), true)) {
                $value = $sanitizer->html($value);
            } elseif (in_array($key, $this->plainTextTranslatableFields(), true)) {
                $value = $sanitizer->plainText($value);
            }
        }

        $this->setTranslationWithoutSanitizing($key, $locale, $value);

        return $this;
    }
}
