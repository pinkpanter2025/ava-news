<?php

namespace App\Services\Pages;

use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\News\NewsFormData;
use App\Services\Support\LocalizedFields;
use Illuminate\Support\Facades\DB;

/**
 * ساخت، ویرایش و حذف نرم صفحات ثابت.
 *
 * چرا سرویس مرکزی: فرم پنل و هر مسیر دیگر باید نامک یکتا (حتی در برابر صفحه‌ی حذف‌نرم‌شده) و متن اجباری فارسی را رعایت کنند.
 * پاک‌سازی HTML متن در خود مدل (SanitizesTranslations) انجام می‌شود، پس هیچ مسیری آن را دور نمی‌زند.
 */
class PageService
{
    /**
     * @param  array<string, mixed>  $data  title/body/slug/seo_title/seo_description (fa,en) و is_active
     *
     * @throws AdminActionException
     */
    public function create(array $data): Page
    {
        return DB::transaction(function () use ($data): Page {
            $page = new Page;
            $this->fill($page, $data);
            $page->save();

            return $page;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    public function update(Page $page, array $data): Page
    {
        return DB::transaction(function () use ($page, $data): Page {
            $this->fill($page, $data);
            $page->save();

            return $page;
        });
    }

    /** پیام یکسان خطای نامک تکراری (فرم و سرور) */
    public static function duplicateSlugMessage(): string
    {
        return 'این نامک قبلاً برای صفحه دیگری استفاده شده است (ممکن است صفحه حذف‌شده باشد). نامک دیگری بنویسید.';
    }

    /** آیا نامک برای صفحه‌ی دیگری (حتی حذف‌شده) هست؟ ردیف حذف نرم هم نامک را اشغال می‌کند */
    public static function slugExists(string $locale, string $slug, ?int $ignoreId = null): bool
    {
        $column = $locale === 'en' ? 'slug_en' : 'slug_fa';

        return Page::withTrashed()
            ->where($column, $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    private function fill(Page $page, array $data): void
    {
        $titles = LocalizedFields::clean($data['title'] ?? []);
        if (! isset($titles['fa'])) {
            throw new AdminActionException('عنوان فارسی صفحه الزامی است.');
        }

        $bodies = $this->nonBlankBodies(LocalizedFields::clean($data['body'] ?? []));
        if (! isset($bodies['fa'])) {
            throw new AdminActionException('متن فارسی صفحه الزامی است.');
        }

        $ignoreId = $page->exists ? (int) $page->getKey() : null;
        $slugs = LocalizedFields::resolveSlugs(
            $titles,
            LocalizedFields::clean($data['slug'] ?? []),
            fn (string $locale, string $slug): bool => self::slugExists($locale, $slug, $ignoreId),
            self::duplicateSlugMessage(),
        );

        LocalizedFields::replace($page, 'title', $titles);
        LocalizedFields::replace($page, 'body', $bodies);
        // متن بعد از پاک‌سازی HTML ممکن است خالی شده باشد (مثلاً فقط یک تگ script)
        if (NewsFormData::isBlankHtml($page->getTranslation('body', 'fa', false))) {
            throw new AdminActionException('متن فارسی صفحه الزامی است.');
        }
        LocalizedFields::replace($page, 'slug', $slugs);
        LocalizedFields::replace($page, 'seo_title', LocalizedFields::clean($data['seo_title'] ?? []));
        LocalizedFields::replace($page, 'seo_description', LocalizedFields::clean($data['seo_description'] ?? []));
        $page->is_active = (bool) ($data['is_active'] ?? true);
        $page->show_contact_form = (bool) ($data['show_contact_form'] ?? false);
    }

    /**
     * متنی که فقط تگ خالی است (مثل <p></p>) محتوا حساب نمی‌شود.
     *
     * @param  array<string, string>  $bodies
     * @return array<string, string>
     */
    private function nonBlankBodies(array $bodies): array
    {
        return array_filter($bodies, fn (string $html): bool => ! NewsFormData::isBlankHtml($html));
    }
}
