<?php

namespace App\Services\Site;

use App\Enums\NewsType;
use App\Models\AdSlot;
use App\Models\Category;
use App\Models\News;
use App\Models\SliderItem;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * داده‌ی صفحه اصلی: اسلایدر، پربازدیدترین/داغ‌ترین، آخرین اخبار، گزیده، بلوک دسته‌ها، چندرسانه‌ای و تبلیغ‌ها.
 *
 * چرا کش با نسخه‌ی چند گروه: خروجی هم به خبرها، هم به دسته‌ها و هم به اسلایدر بستگی دارد؛
 * نسخه‌ی هر سه در کلید است تا تغییر هر کدام فوراً اثر کند. هر بخش فقط با روشن بودن ویژگی‌اش ساخته می‌شود.
 */
class HomePageData
{
    private const TTL = 300;

    /** «آخرین اخبار» یک ردیف ۴ کارتی است (مثل نمونه‌ی مرجع) */
    private const LATEST_LIMIT = 4;

    private const SIDE_LIST_LIMIT = 4;

    private const SELECTED_LIMIT = 4;

    private const CATEGORY_BLOCKS = 3;

    /** بیشترین خبر لازم برای سبک‌ها (فهرست دوستونه ۸ خبر می‌خواهد)؛ هر سبک فقط به اندازه‌ی خودش نشان می‌دهد */
    private const CATEGORY_BLOCK_NEWS = 8;

    private const MULTIMEDIA_LIMIT = 4;

    /** سهم هر نوع در بخش چندرسانه‌ای صفحه اصلی */
    private const MULTIMEDIA_QUOTA = ['video' => 2, 'podcast' => 1, 'infographic' => 1];

    /** «داغ‌ترین»: خبرهایی که در این چند ساعت اخیر بیشترین بازدید را داشته‌اند */
    private const HOT_WINDOW_HOURS = 24;

    /** «پربازدیدترین»: خبرهایی که در این چند روز اخیر بیشترین بازدید را داشته‌اند */
    private const MOST_VIEWED_WINDOW_DAYS = 7;

    /** «گزیده»: پربازدیدترین خبرهای این چند روز که جای دیگر صفحه نیامده‌اند */
    private const SELECTED_WINDOW_DAYS = 30;

    /** کلید جایگاه‌های تبلیغ صفحه اصلی */
    private const SIDEBAR_AD_KEYS = ['home_sidebar', 'home_sidebar_2'];

    public function __construct(
        private readonly SiteCache $cache,
        private readonly FeatureService $features,
        private readonly NewsCardPresenter $presenter,
        private readonly AdPayload $adPayload,
        private readonly CategoryBlockStyles $styles,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function forLocale(string $locale): array
    {
        $flags = [
            (int) $this->features->isEnabled('home_slider'),
            (int) $this->features->isEnabled('most_viewed'),
            (int) $this->features->isEnabled('hottest_news'),
        ];
        $name = implode(':', ['home', $locale, implode('', $flags), $this->cache->version(SiteCache::GROUP_CATEGORIES), $this->cache->version(SiteCache::GROUP_SLIDER)]);

        /** @var array<string, mixed> */
        $content = $this->cache->remember(SiteCache::GROUP_NEWS, $name, self::TTL, fn (): array => $this->build($locale));

        // تبلیغ‌ها بازه‌ی زمانی دارند و کش جدا و کوتاه می‌گیرند
        $content['ads'] = $this->features->isEnabled('ads') ? $this->ads() : [];

        return $content;
    }

    /**
     * @return array<string, mixed>
     */
    private function build(string $locale): array
    {
        $visible = $this->visibleCategories();
        $visibleIds = array_values($visible->pluck('id')->all());

        $slider = $this->features->isEnabled('home_slider') ? $this->slider($visibleIds, $locale) : [];
        $latest = $this->presenter->baseQuery($visibleIds, $locale)->orderByDesc('published_at')->limit(self::LATEST_LIMIT)->get();

        $shownIds = array_merge(array_column($slider, 'id'), $latest->modelKeys());

        // «داغ‌ترین» اول ساخته می‌شود و خبرهایش از «پربازدیدترین» کنار می‌روند تا یک خبر در هر دو فهرست تکرار نشود
        $hottest = $this->features->isEnabled('hottest_news')
            ? $this->presenter->topByVisits($visibleIds, $locale, now()->subHours(self::HOT_WINDOW_HOURS), self::SIDE_LIST_LIMIT)
            : new EloquentCollection;
        $mostViewed = $this->features->isEnabled('most_viewed')
            ? $this->presenter->topByVisits($visibleIds, $locale, now()->subDays(self::MOST_VIEWED_WINDOW_DAYS), self::SIDE_LIST_LIMIT, array_values($hottest->pluck('id')->all()))
            : new EloquentCollection;

        return [
            'slider' => $slider,
            'most_viewed' => $this->cards($mostViewed, $locale),
            'hottest' => $this->cards($hottest, $locale),
            'latest' => $this->cards($latest, $locale),
            'selected' => $this->selected($visibleIds, $locale, $shownIds),
            'category_blocks' => $this->categoryBlocks($visible, $locale),
            'multimedia' => $this->multimedia($visibleIds, $locale),
        ];
    }

    /**
     * چندرسانه‌ای ترکیبی: جدیدترین ۲ ویدیو، ۱ پادکست و ۱ اینفوگرافی؛ اگر نوعی کم بود با جدیدترین‌های بقیه پر می‌شود.
     * نتیجه به ترتیب تاریخ انتشار (جدیدترین اول) نمایش داده می‌شود.
     *
     * @param  list<int>  $visibleIds
     * @return list<array<string, mixed>>
     */
    private function multimedia(array $visibleIds, string $locale): array
    {
        $picked = [];
        foreach (self::MULTIMEDIA_QUOTA as $type => $count) {
            $items = $this->presenter->baseQuery($visibleIds, $locale)->where('type', $type)->orderByDesc('published_at')->limit($count)->get();
            foreach ($items as $item) {
                $picked[$item->id] = $item;
            }
        }

        $missing = self::MULTIMEDIA_LIMIT - count($picked);
        if ($missing > 0) {
            $fill = $this->presenter->baseQuery($visibleIds, $locale)
                ->where('type', '!=', NewsType::Text->value)
                ->whereNotIn('id', array_keys($picked))
                ->orderByDesc('published_at')
                ->limit($missing)
                ->get();
            foreach ($fill as $item) {
                $picked[$item->id] = $item;
            }
        }

        $sorted = collect($picked)->sortByDesc(fn (News $news) => $news->published_at?->getTimestamp() ?? 0)->values();

        return $this->cards(new EloquentCollection($sorted->all()), $locale);
    }

    /**
     * دسته‌های قابل‌نمایش (فعال و با والد فعال) با ترتیب مدیر.
     *
     * @return Collection<int, Category>
     */
    private function visibleCategories(): Collection
    {
        return Category::query()->publiclyVisible()->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'slug', 'parent_id', 'sort_order', 'home_style']);
    }

    /**
     * @param  list<int>  $visibleIds
     * @return list<array<string, mixed>>
     */
    private function slider(array $visibleIds, string $locale): array
    {
        $order = SliderItem::query()->forSite()->pluck('news_id')->all();
        if ($order === []) {
            return [];
        }

        $byId = $this->presenter->baseQuery($visibleIds, $locale)->whereIn('id', $order)->get()->keyBy('id');
        $cards = [];

        // ترتیب را مدیر در پنل تعیین کرده است، نه کوئری
        foreach ($order as $id) {
            $news = $byId->get($id);
            if ($news instanceof News) {
                $cards[] = $this->presenter->card($news, $locale);
            }
        }

        return $cards;
    }

    /**
     * «گزیده»: اول خبرهای تیک‌خورده‌ی دبیر (جدیدترین اول)؛ اگر کمتر از سقف بود با پربازدیدترین‌های ۳۰ روز اخیر
     * (به‌جز خبرهایی که جای دیگر صفحه آمده‌اند) پر می‌شود.
     *
     * @param  list<int>  $visibleIds
     * @param  list<int>  $shownIds
     * @return list<array<string, mixed>>
     */
    private function selected(array $visibleIds, string $locale, array $shownIds): array
    {
        $featured = $this->presenter->baseQuery($visibleIds, $locale)
            ->where('is_featured', true)
            ->orderByDesc('published_at')
            ->limit(self::SELECTED_LIMIT)
            ->get();

        $missing = self::SELECTED_LIMIT - $featured->count();
        $filler = $missing > 0
            ? $this->presenter->topViewed($visibleIds, $locale, now()->subDays(self::SELECTED_WINDOW_DAYS), $missing, array_merge($shownIds, $featured->modelKeys()))
            : collect();

        return $this->cards($featured->concat($filler), $locale);
    }

    /**
     * بلوک چند دسته‌ی اول (به ترتیب مدیر) که خبر دارند؛ خبر زیردسته‌ها هم در بلوک والد می‌آید.
     *
     * @param  Collection<int, Category>  $visible
     * @return list<array{name: string, url: string, style: string, top: array<string, mixed>, items: list<array<string, mixed>>}>
     */
    private function categoryBlocks(Collection $visible, string $locale): array
    {
        $prefix = $locale === 'en' ? '/en' : '';
        $visibleIds = array_values($visible->pluck('id')->all());
        $children = $visible->whereNotNull('parent_id')->groupBy('parent_id');
        $blocks = [];
        $explicit = [];

        foreach ($visible->whereNull('parent_id') as $root) {
            if (count($blocks) >= self::CATEGORY_BLOCKS) {
                break;
            }

            $ids = array_merge([$root->id], collect($children->get($root->id, []))->pluck('id')->all());
            $news = $this->presenter->baseQuery($visibleIds, $locale)
                ->whereIn('category_id', $ids)
                ->orderByDesc('published_at')
                ->limit(self::CATEGORY_BLOCK_NEWS)
                ->get();

            if ($news->isEmpty()) {
                continue;
            }

            $cards = $this->cards($news, $locale);
            $name = $root->getTranslation('name', $locale, false) ?: $root->getTranslation('name', 'fa', false);
            $slug = $root->getTranslation('slug', $locale, false) ?: $root->getTranslation('slug', 'fa', false);

            $blocks[] = [
                'name' => $name,
                'url' => $prefix.'/category/'.rawurlencode($slug),
                'top' => $cards[0],
                'items' => array_slice($cards, 1),
            ];
            $explicit[] = $root->home_style;
        }

        // سبک بعد از دانستن بلوک‌های واقعی (دسته‌ی بی‌خبر نمایش داده نمی‌شود) تعیین می‌شود
        $styles = $this->styles->assign($explicit);

        return array_map(
            fn (array $block, int $index): array => [...$block, 'style' => $styles[$index]->value],
            $blocks,
            array_keys($blocks),
        );
    }

    /**
     * تبلیغ‌های فعال هر جایگاه (تصویری یا کدی داخل iframe امن).
     *
     * @return array<string, array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, srcdoc?: string}>
     */
    private function ads(): array
    {
        /** @var array<string, array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, srcdoc?: string}> */
        return $this->cache->remember(SiteCache::GROUP_ADS, 'home', 60, function (): array {
            $ads = [];

            foreach (AdSlot::query()->live()->whereIn('key', self::SIDEBAR_AD_KEYS)->get() as $slot) {
                $payload = $this->adPayload->fromSlot($slot);
                if ($payload !== null) {
                    $ads[$slot->key] = $payload;
                }
            }

            return $ads;
        });
    }

    /**
     * @param  Collection<int, News>  $news
     * @return list<array<string, mixed>>
     */
    private function cards(Collection $news, string $locale): array
    {
        return array_values($news->map(fn (News $item): array => $this->presenter->card($item, $locale))->all());
    }
}
