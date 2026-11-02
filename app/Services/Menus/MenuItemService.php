<?php

namespace App\Services\Menus;

use App\Enums\SpecialMenuLink;
use App\Models\Category;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Page;
use App\Services\AdminActionException;
use App\Services\Support\LocalizedFields;
use App\Services\Support\SiblingOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * همه قواعد ساخت، ویرایش، حذف و ترتیب آیتم‌های منو.
 *
 * چرا سرویس مرکزی: فرم پنل و دکمه‌ها از اینجا می‌گذرند تا قواعد (حداکثر دو سطح، حلقه، آدرس امن، قفل حذف)
 * با دستکاری درخواست Livewire دور زده نشود. همه تغییرات با save()/delete() روی خود مدل است تا observer کش منو اجرا شود.
 */
class MenuItemService
{
    public const LINK_CATEGORY = 'category';

    public const LINK_PAGE = 'page';

    public const LINK_CUSTOM = 'custom';

    public const LINK_SPECIAL = 'special';

    /** بیشترین عمق منو: آیتم سطح اول + زیرآیتم (دو سطح) */
    public const MAX_DEPTH = 2;

    /** سقف طول عنوان آیتم */
    private const MAX_TITLE_LENGTH = 100;

    /** سقف طول آدرس */
    private const MAX_URL_LENGTH = 2048;

    /**
     * @param  array<string, mixed>  $data  title (fa,en)، parent_id، link_type، category_id، page_id، url، special، is_active
     *
     * @throws AdminActionException
     */
    public function create(Menu $menu, array $data): MenuItem
    {
        return DB::transaction(function () use ($menu, $data): MenuItem {
            $item = new MenuItem;
            $item->menu_id = $menu->getKey();
            $this->fillItem($item, $data);
            $item->sort_order = $this->nextSortOrder($menu, $item->parent_id);
            $item->save();

            return $item;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    public function update(MenuItem $item, array $data): MenuItem
    {
        return DB::transaction(function () use ($item, $data): MenuItem {
            $oldParent = $item->parent_id;
            $this->fillItem($item, $data);

            // آیتم با تغییر والد، آخر گروه جدید می‌رود (شماره‌ی قبلی در گروه تازه معنا ندارد)
            if ($item->parent_id !== $oldParent) {
                $item->sort_order = $this->nextSortOrder($item->menu, $item->parent_id);
            }

            $item->save();

            return $item;
        });
    }

    /**
     * حذف آیتم؛ آیتم دارای زیرآیتم رد می‌شود.
     *
     * @throws AdminActionException
     */
    public function delete(MenuItem $item): void
    {
        $reason = $item->deletionBlockReason();
        if ($reason !== null) {
            throw new AdminActionException($reason);
        }

        if (! $item->delete()) {
            throw new AdminActionException('حذف آیتم انجام نشد.');
        }
    }

    /**
     * جابه‌جایی یک جا بالا/پایین در میان هم‌والدها (همان منو و همان والد).
     *
     * @return bool false اگر آیتم از قبل اول یا آخر گروهش است
     *
     * @throws AdminActionException
     */
    public function move(MenuItem $item, string $direction): bool
    {
        return DB::transaction(fn (): bool => SiblingOrder::move($this->siblingsOf($item->menu_id, $item->parent_id), $item, $direction));
    }

    /**
     * ترتیب کامل زیرمجموعه‌ی یک والد را اعمال می‌کند؛ فهرست باید دقیقاً همه‌ی هم‌والدها باشد.
     *
     * @param  list<int|string>  $orderedIds
     *
     * @throws AdminActionException
     */
    public function reorderWithinParent(Menu $menu, ?int $parentId, array $orderedIds): void
    {
        DB::transaction(fn () => SiblingOrder::apply($this->siblingsOf($menu->getKey(), $parentId), $orderedIds));
    }

    /**
     * گزینه‌های انتخاب والد: فقط آیتم‌های سطح اول همان منو، به‌جز خود آیتم.
     *
     * @return array<int, string>
     */
    public function parentOptions(Menu $menu, ?MenuItem $except = null): array
    {
        $options = [];

        $roots = $menu->items()
            ->whereNull('parent_id')
            ->when($except?->exists, fn (Builder $query) => $query->whereKeyNot($except?->getKey()))
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'title', 'is_active']);

        foreach ($roots as $root) {
            $options[(int) $root->getKey()] = $root->getTranslation('title', 'fa').($root->is_active ? '' : ' (غیرفعال)');
        }

        return $options;
    }

    /** نوع لینک ذخیره‌شده‌ی یک آیتم برای پر کردن فرم ویرایش */
    public function linkTypeOf(MenuItem $item): string
    {
        if ($item->linkable_type === Category::class) {
            return self::LINK_CATEGORY;
        }
        if ($item->linkable_type === Page::class) {
            return self::LINK_PAGE;
        }

        return SpecialMenuLink::tryFrom((string) $item->url) !== null ? self::LINK_SPECIAL : self::LINK_CUSTOM;
    }

    /**
     * آدرس سفارشی امن: مسیر نسبی داخلی (/about) یا http/https کامل.
     * چرا سخت‌گیرانه: آدرس در href منوی همه‌ی صفحات می‌نشیند؛ javascript:، data:، آدرس بدون طرح، «//host»
     * و کاراکتر کنترلی/فاصله (برای جدا کردن ورودی) رد می‌شوند.
     *
     * @throws AdminActionException
     */
    public static function validatedUrl(string $raw): string
    {
        $url = trim($raw);
        $invalid = new AdminActionException('آدرس معتبر نیست؛ فقط مسیر داخلی (مثل /about) یا آدرس کامل http و https مجاز است.');

        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw $invalid;
        }

        if (str_starts_with($url, '/')) {
            // «//host» آدرس خارجی بدون طرح است
            if (str_starts_with($url, '//')) {
                throw $invalid;
            }

            return $url;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        // user@host برای فریب کاربر (http://good.com@evil.com) رد می‌شود
        if (! is_array($parts) || ! in_array($scheme, ['http', 'https'], true) || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw $invalid;
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    private function fillItem(MenuItem $item, array $data): void
    {
        $titles = LocalizedFields::clean($data['title'] ?? []);
        if (! isset($titles['fa'])) {
            throw new AdminActionException('عنوان فارسی آیتم الزامی است.');
        }
        foreach ($titles as $title) {
            if (mb_strlen($title) > self::MAX_TITLE_LENGTH) {
                throw new AdminActionException('عنوان آیتم حداکثر '.self::MAX_TITLE_LENGTH.' نویسه می‌تواند باشد.');
            }
        }

        $link = $this->resolveLink($data);

        $item->parent_id = $this->resolveParentId($data['parent_id'] ?? null, $item);
        $item->linkable_type = $link['linkable_type'];
        $item->linkable_id = $link['linkable_id'];
        $item->url = $link['url'];
        $item->is_active = (bool) ($data['is_active'] ?? true);
        LocalizedFields::replace($item, 'title', $titles);
    }

    /**
     * مقصد آیتم: دسته، صفحه، آدرس سفارشی یا آدرس ویژه (دقیقاً یکی).
     *
     * @param  array<string, mixed>  $data
     * @return array{linkable_type: class-string|null, linkable_id: int|null, url: string|null}
     *
     * @throws AdminActionException
     */
    private function resolveLink(array $data): array
    {
        $type = is_string($data['link_type'] ?? null) ? $data['link_type'] : '';

        return match ($type) {
            self::LINK_CATEGORY => $this->modelLink(Category::class, $data['category_id'] ?? null, 'دسته'),
            self::LINK_PAGE => $this->modelLink(Page::class, $data['page_id'] ?? null, 'صفحه'),
            self::LINK_CUSTOM => ['linkable_type' => null, 'linkable_id' => null, 'url' => self::validatedUrl((string) ($data['url'] ?? ''))],
            self::LINK_SPECIAL => ['linkable_type' => null, 'linkable_id' => null, 'url' => $this->specialUrl($data['special'] ?? null)],
            default => throw new AdminActionException('نوع لینک آیتم را انتخاب کنید.'),
        };
    }

    /**
     * @param  class-string<Category|Page>  $class
     * @return array{linkable_type: class-string, linkable_id: int, url: null}
     *
     * @throws AdminActionException
     */
    private function modelLink(string $class, mixed $id, string $label): array
    {
        // مدل حذف‌نرم‌شده به‌صورت پیش‌فرض پیدا نمی‌شود، پس لینک به دسته/صفحه‌ی حذف‌شده رد می‌شود
        if (! is_numeric($id) || ! $class::query()->whereKey((int) $id)->exists()) {
            throw new AdminActionException("{$label} انتخاب‌شده معتبر نیست.");
        }

        return ['linkable_type' => $class, 'linkable_id' => (int) $id, 'url' => null];
    }

    /** @throws AdminActionException */
    private function specialUrl(mixed $value): string
    {
        $special = is_string($value) ? SpecialMenuLink::tryFrom($value) : null;

        if ($special === null) {
            throw new AdminActionException('آدرس ویژه‌ی انتخاب‌شده معتبر نیست.');
        }

        return $special->value;
    }

    /**
     * والد باید آیتم سطح اولِ همان منو باشد؛ آیتم نمی‌تواند والد خودش باشد و آیتمِ دارای زیرآیتم نمی‌تواند زیرآیتم شود.
     * این قواعد با هم عمق دو سطح را تضمین می‌کنند و حلقه را غیرممکن می‌کنند.
     *
     * @throws AdminActionException
     */
    private function resolveParentId(mixed $parentId, MenuItem $item): ?int
    {
        $id = is_numeric($parentId) && (int) $parentId > 0 ? (int) $parentId : null;

        if ($id === null) {
            return null;
        }

        if ($item->exists && $item->getKey() === $id) {
            throw new AdminActionException('یک آیتم نمی‌تواند والد خودش باشد.');
        }

        // والدی که تغییر نکرده دوباره بررسی نمی‌شود (مثلاً والد بعداً غیرفعال شده باشد)
        if ($item->exists && $item->parent_id === $id) {
            return $id;
        }

        $parent = MenuItem::query()->find($id, ['id', 'menu_id', 'parent_id']);
        if ($parent === null || $parent->menu_id !== $item->menu_id) {
            throw new AdminActionException('آیتم والد انتخاب‌شده معتبر نیست.');
        }

        if ($parent->parent_id !== null) {
            throw new AdminActionException('حداکثر عمق منو دو سطح است؛ زیرآیتم نمی‌تواند والد آیتم دیگری باشد.');
        }

        if ($item->exists && $item->children()->exists()) {
            throw new AdminActionException('این آیتم زیرآیتم دارد، پس نمی‌تواند زیرآیتم آیتم دیگری شود.');
        }

        return $id;
    }

    /**
     * هم‌والدهای یک گروه در یک منو.
     *
     * @return Builder<MenuItem>
     */
    private function siblingsOf(int $menuId, ?int $parentId): Builder
    {
        return MenuItem::query()->where('menu_id', $menuId)->where('parent_id', $parentId);
    }

    private function nextSortOrder(Menu $menu, ?int $parentId): int
    {
        return (int) $this->siblingsOf((int) $menu->getKey(), $parentId)->max('sort_order') + 1;
    }
}
