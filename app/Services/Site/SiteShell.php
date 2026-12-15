<?php

namespace App\Services\Site;

use App\Models\Category;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\News;
use App\Models\Page;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use App\Services\Prices\EffectivePrice;
use App\Support\PersianFormat;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Carbon;

/**
 * داده‌های قالب مشترک سایت عمومی: نوار فوری، نوار قیمت، منوها و تاریخ هدر.
 *
 * چرا یک سرویس جدا: این داده‌ها در همه‌ی صفحات لازم‌اند؛ اینجا یک‌بار و کش‌شده ساخته می‌شوند
 * و هر بخش فقط وقتی کوئری می‌زند که ویژگی‌اش در «مدیریت ویژگی‌ها» روشن باشد.
 */
class SiteShell
{
    /** خبر فوری با گذشتن مهلتش بدون هیچ job ای باید محو شود؛ پس کش کوتاه است */
    private const BREAKING_TTL = 60;

    private const BREAKING_LIMIT = 10;

    private const PRICES_TTL = 300;

    private const MENU_TTL = 3600;

    private const LAST_UPDATED_TTL = 60;

    public function __construct(
        private readonly SiteCache $cache,
        private readonly FeatureService $features,
    ) {}

    /**
     * همه‌ی داده‌های قالب برای یک زبان.
     *
     * @return array<string, mixed>
     */
    public function forLocale(string $locale): array
    {
        $now = Carbon::now();

        return [
            'locale' => $locale,
            'dir' => $locale === 'en' ? 'ltr' : 'rtl',
            'date_label' => $locale === 'fa' ? PersianFormat::date($now, 'l j F Y') : $now->englishDayOfWeek.', '.$now->englishMonth.' '.$now->day.', '.$now->year,
            // کلید مدیریت ویژگی‌ها باید واقعاً خاموش‌کننده‌ی زمان آخرین به‌روزرسانی باشد.
            'last_updated' => $this->features->isEnabled('last_updated') ? $this->lastUpdated($locale) : null,
            'breaking' => $this->features->isEnabled('breaking_ticker') ? $this->breaking($locale) : [],
            'prices' => $this->features->isEnabled('price_ticker') ? $this->prices($locale) : [],
            'menus' => [
                'header' => $this->menu('header', $locale),
                'footer' => $this->menu('footer', $locale),
                'footer_categories' => $this->menu('footer_categories', $locale),
            ],
            // عنوان ستون‌های فوتر همان عنوان منوهاست و از سازنده‌ی منو ویرایش می‌شود
            'footer_titles' => [
                'footer' => $this->menuTitle('footer', $locale),
                'footer_categories' => $this->menuTitle('footer_categories', $locale),
            ],
        ];
    }

    /**
     * عنوان خبرهای فوریِ منقضی‌نشده و منتشرشده.
     *
     * @return list<array{id: int, title: string, url: string}>
     */
    public function breaking(string $locale): array
    {
        /** @var list<array{id: int, title: string, url: string}> */
        return $this->cache->remember(SiteCache::GROUP_BREAKING, 'shell:'.$locale, self::BREAKING_TTL, function () use ($locale): array {
            return News::query()
                ->breakingActive()
                // دسته‌ی غیرفعال یا دارای والد غیرفعال در صفحه‌ی خبر ۴۰۴ می‌شود و نباید در نوار فوری بماند.
                ->whereIn('category_id', Category::query()->publiclyVisible()->select('id'))
                ->when($locale === 'en', fn ($query) => $query->where('en_enabled', true))
                ->orderByDesc('published_at')
                ->limit(self::BREAKING_LIMIT)
                ->get(['id', 'title', 'slug'])
                ->map(fn (News $news): array => [
                    'id' => $news->id,
                    'title' => $this->localized($news, 'title', $locale),
                    'url' => $this->prefix($locale).$news->publicPath($locale),
                ])
                ->all();
        });
    }

    /**
     * اقلام نوار قیمت با آخرین قیمت ثبت‌شده؛ اقلام بدون قیمت نمایش داده نمی‌شوند.
     *
     * @return list<array{key: string, name: string, price: string, change: string|null, direction: string|null}>
     */
    public function prices(string $locale): array
    {
        return $this->priceRows('show_in_ticker', 'ticker:'.$locale, $locale);
    }

    /**
     * اقلام جدول قیمت صفحه‌ی اقتصاد (همان قالب نوار، با ستون show_in_table).
     *
     * @return list<array{key: string, name: string, price: string, change: string|null, direction: string|null}>
     */
    public function priceTable(string $locale): array
    {
        return $this->priceRows('show_in_table', 'table:'.$locale, $locale);
    }

    /**
     * @return list<array{key: string, name: string, price: string, change: string|null, direction: string|null}>
     */
    private function priceRows(string $flagColumn, string $cacheName, string $locale): array
    {
        /** @var list<array{key: string, name: string, price: string, change: string|null, direction: string|null}> */
        return $this->cache->remember(SiteCache::GROUP_PRICES, $cacheName, self::PRICES_TTL, function () use ($locale, $flagColumn): array {
            $items = PriceItem::query()
                ->where($flagColumn, true)
                ->orderBy('sort_order')->orderBy('id')
                ->get();

            if ($items->isEmpty()) {
                return [];
            }

            // قیمت نمایشی هر قلم (اولویت خودکار، با برگشت به دستی وقتی خودکار کهنه یا خطادار است) با چند کوئری ثابت
            $latest = app(EffectivePrice::class)->resolve(array_map('intval', $items->modelKeys()));

            $rows = [];
            foreach ($items as $item) {
                $history = $latest[$item->id]['history'] ?? null;
                if ($history === null) {
                    continue;
                }

                $rows[] = $this->priceRow($item, $history, $locale);
            }

            return $rows;
        });
    }

    /**
     * منوی هدر یا فوتر به‌صورت درخت دوسطحی.
     *
     * @return list<array{id: int, title: string, url: string, children: list<array{id: int, title: string, url: string}>}>
     */
    public function menu(string $location, string $locale): array
    {
        // لینک آیتم دسته/صفحه به نامک آن‌ها بستگی دارد؛ پس نسخه‌ی گروه‌های دسته و صفحه هم در کلید است
        $name = implode(':', ['shell', $location, $locale, $this->cache->version(SiteCache::GROUP_CATEGORIES), $this->cache->version(SiteCache::GROUP_PAGES)]);

        /** @var list<array{id: int, title: string, url: string, children: list<array{id: int, title: string, url: string}>}> */
        return $this->cache->remember(SiteCache::GROUP_MENUS, $name, self::MENU_TTL, function () use ($location, $locale): array {
            $menu = Menu::query()->where('location', $location)->first();
            if ($menu === null) {
                return [];
            }

            // یک کوئری برای همه‌ی آیتم‌ها و یک کوئری برای هر نوع مقصد (دسته/صفحه)
            $items = MenuItem::query()
                ->where('menu_id', $menu->id)
                ->where('is_active', true)
                ->with(['linkable' => fn (MorphTo $morphTo) => $morphTo->morphWith([Category::class => ['parent']])])
                ->orderBy('sort_order')->orderBy('id')
                ->get();

            $children = $items->whereNotNull('parent_id')->groupBy('parent_id');
            $tree = [];

            foreach ($items->whereNull('parent_id') as $root) {
                $url = $this->itemUrl($root, $locale);
                if ($url === null) {
                    continue; // مقصد حذف یا نامعتبر شده
                }

                $subItems = [];
                foreach ($children->get($root->id, []) as $child) {
                    $childUrl = $this->itemUrl($child, $locale);
                    if ($childUrl !== null) {
                        $subItems[] = ['id' => $child->id, 'title' => $this->localized($child, 'title', $locale), 'url' => $childUrl];
                    }
                }

                $tree[] = ['id' => $root->id, 'title' => $this->localized($root, 'title', $locale), 'url' => $url, 'children' => $subItems];
            }

            return $tree;
        });
    }

    /** عنوان منو (عنوان ستون فوتر)؛ رشته‌ی خالی یعنی منو یا عنوانش نیست */
    public function menuTitle(string $location, string $locale): string
    {
        return (string) $this->cache->remember(SiteCache::GROUP_MENUS, implode(':', ['shell-title', $location, $locale]), self::MENU_TTL, function () use ($location, $locale): string {
            $menu = Menu::query()->where('location', $location)->first();

            return $menu === null ? '' : $this->localized($menu, 'title', $locale);
        });
    }

    /** ساعت انتشار تازه‌ترین خبر منتشرشده برای «آخرین بروزرسانی» هدر */
    private function lastUpdated(string $locale): ?string
    {
        $time = $this->cache->remember(SiteCache::GROUP_NEWS, 'last-updated', self::LAST_UPDATED_TTL, function (): ?string {
            $latest = News::query()->published()->max('published_at');

            return $latest === null ? null : Carbon::parse($latest)->toIso8601String();
        });

        if ($time === null) {
            return null;
        }

        $date = Carbon::parse($time);

        return $locale === 'fa' ? PersianFormat::digits($date->format('H:i')) : $date->format('H:i');
    }

    /**
     * @return array{key: string, name: string, price: string, change: string|null, direction: string|null}
     */
    private function priceRow(PriceItem $item, PriceHistory $history, string $locale): array
    {
        $change = $history->change_percent === null ? null : (float) $history->change_percent;
        $format = fn (float $value, int $decimals = 0): string => $locale === 'fa' ? PersianFormat::number($value, $decimals) : number_format($value, $decimals);

        return [
            'key' => $item->key,
            'name' => $this->localized($item, 'name', $locale),
            'price' => $format((float) $history->price),
            'change' => $change === null || $change === 0.0 ? null : $format(abs($change), 1).($locale === 'fa' ? '٪' : '%'),
            'direction' => $change === null || $change === 0.0 ? null : ($change > 0 ? 'up' : 'down'),
        ];
    }

    /** آدرس آیتم منو؛ null یعنی مقصدش دیگر وجود ندارد (دسته/صفحه‌ی حذف‌شده) */
    private function itemUrl(MenuItem $item, string $locale): ?string
    {
        $target = $item->linkable;

        if ($item->linkable_type === null) {
            $url = (string) $item->url;

            // آدرس خارجی دست‌نخورده می‌ماند؛ آدرس داخلی در نسخه‌ی انگلیسی زیر /en می‌رود
            if (! str_starts_with($url, '/')) {
                return $url;
            }

            // مسیرهای عضویت فقط فارسی دارند؛ پیشوند /en آن‌ها را به لینک ۴۰۴ تبدیل می‌کرد.
            if (in_array($url, ['/login', '/register', '/profile', '/saved'], true)) {
                return $url;
            }

            return ($this->prefix($locale).($url === '/' ? '' : $url)) ?: '/';
        }

        return match (true) {
            $target instanceof Category => $target->isPubliclyVisible() ? $this->prefix($locale).'/category/'.rawurlencode($this->localized($target, 'slug', $locale)) : null,
            $target instanceof Page => $this->prefix($locale).'/page/'.rawurlencode($this->localized($target, 'slug', $locale)),
            default => null,
        };
    }

    /** مقدار ترجمه‌شده؛ اگر نسخه‌ی زبان خالی بود به فارسی برمی‌گردد */
    private function localized(News|Menu|MenuItem|PriceItem|Category|Page $model, string $field, string $locale): string
    {
        $value = $model->getTranslation($field, $locale, false);

        return $value !== '' ? $value : $model->getTranslation($field, 'fa', false);
    }

    private function prefix(string $locale): string
    {
        return $locale === 'en' ? '/en' : '';
    }
}
