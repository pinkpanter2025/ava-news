<?php

namespace App\Services\Site;

use App\Enums\NewsType;
use App\Models\AdSlot;
use App\Models\Bookmark;
use App\Models\Category;
use App\Models\News;
use App\Models\Tag;
use App\Models\User;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use App\Support\PersianFormat;
use Carbon\Carbon as MutableCarbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Morilog\Jalali\Jalalian;

/**
 * داده‌ی صفحه‌های فهرستی: دسته، برچسب، نویسنده، جستجو و آرشیو.
 *
 * همه یک شکل خروجی دارند (عنوان، فهرست کارت‌ها، صفحه‌بندی) تا یک کامپوننت React همه را نشان دهد.
 * فهرست‌ها صفحه‌بندی می‌شوند و رابطه‌ها از پیش بارگذاری می‌شوند (بدون N+1). فهرست دسته و برچسب با نسخه‌ی خبر کش می‌شود.
 */
class ListingPageData
{
    public const PER_PAGE = 12;

    /** نامک ریشه‌ی دسته‌ی اقتصاد؛ جدول قیمت فقط زیر همین دسته (و زیردسته‌هایش) نمایش داده می‌شود */
    private const ECONOMY_SLUGS = ['اقتصاد', 'economy'];

    private const CACHE_TTL = 300;

    public function __construct(
        private readonly SiteCache $cache,
        private readonly FeatureService $features,
        private readonly NewsCardPresenter $presenter,
        private readonly SiteShell $shell,
        private readonly AdPayload $ads,
    ) {}

    /** @return list<int> */
    private function visibleIds(): array
    {
        /** @var list<int> */
        return $this->cache->remember(SiteCache::GROUP_CATEGORIES, 'visible-ids', self::CACHE_TTL, fn (): array => array_values(Category::query()->publiclyVisible()->pluck('id')->all()));
    }

    /**
     * صفحه‌ی دسته (خبرهای خودش و زیردسته‌های قابل‌نمایش)؛ null اگر دسته نیست یا پنهان است.
     *
     * @return array<string, mixed>|null
     */
    public function category(string $slug, int $page, string $locale, string $path): ?array
    {
        $column = $locale === 'en' ? 'slug_en' : 'slug_fa';
        $category = Category::query()->publiclyVisible()->with('parent')->where($column, $slug)->first();
        if ($category === null) {
            return null;
        }

        $children = Category::query()->publiclyVisible()->where('parent_id', $category->id)->orderBy('sort_order')->orderBy('id')->get(['id', 'name', 'slug', 'parent_id']);
        $ids = array_merge([$category->id], $children->modelKeys());
        $prefix = $this->prefix($locale);
        $economy = $this->isEconomy($category);

        $listing = $this->listing(
            $this->presenter->baseQuery($this->visibleIds(), $locale)->whereIn('category_id', $ids)->orderByDesc('published_at'),
            $page, $locale, $path,
            "category:{$category->id}:{$locale}:{$page}",
        );

        return $listing + [
            'kind' => 'category',
            // hreflang فقط وقتی نامک انگلیسی دارد؛ فید همین دسته برای autodiscovery
            'alternates' => [
                'fa' => url('/category/'.rawurlencode((string) $category->getAttribute('slug_fa'))),
                'en' => (string) $category->getAttribute('slug_en') !== '' ? url('/en/category/'.rawurlencode((string) $category->getAttribute('slug_en'))) : null,
            ],
            'feed' => ['slug' => $this->text($category, 'slug', $locale), 'name' => $this->text($category, 'name', $locale)],
            'heading' => $this->text($category, 'name', $locale),
            'description' => '',
            'parent' => $category->parent === null ? null : ['name' => $this->text($category->parent, 'name', $locale), 'url' => $prefix.'/category/'.rawurlencode($this->text($category->parent, 'slug', $locale))],
            'subcategories' => $children->map(fn (Category $child): array => [
                'name' => $this->text($child, 'name', $locale),
                'url' => $prefix.'/category/'.rawurlencode($this->text($child, 'slug', $locale)),
            ])->values()->all(),
            'price_table' => $economy && $this->features->isEnabled('price_table_economy') ? $this->shell->priceTable($locale) : [],
            'ad' => $this->features->isEnabled('ads') ? $this->ad('category_sidebar') : null,
        ];
    }

    /**
     * جستجوی تیتر و لید روی دیتابیس.
     *
     * با واژه‌های ۳ نویسه‌ای و بیشتر از ایندکس FULLTEXT استفاده می‌شود (هر واژه پیشوند-جستجو، همه باید باشند). واژه‌ی کوتاه‌تر از ۳ نویسه
     * در ایندکس InnoDB نمی‌آید (innodb_ft_min_token_size)؛ پس فقط برای آن حالت به LIKE روی همان دو ستون برمی‌گردیم.
     *
     * @param  list<int>  $visible
     * @return Builder<News>
     */
    private function databaseSearch(string $term, array $visible, string $locale): Builder
    {
        $query = $this->presenter->decorate(News::query(), $visible, $locale)->orderByDesc('published_at');
        // نیم‌فاصله در متن فارسی جداکننده‌ی واژه است؛ علامت‌های عملگر FULLTEXT حذف می‌شوند تا ورودی کاربر عملگر نشود
        $tokens = preg_split('/[\s\x{200C}+\-<>()~*"@]+/u', $term, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($tokens !== [] && config('scout.news_fulltext') && min(array_map('mb_strlen', $tokens)) >= 3) {
            return $query->whereRaw('MATCH(search_title, search_lead) AGAINST (? IN BOOLEAN MODE)', [implode(' ', array_map(fn (string $token): string => '+'.$token.'*', $tokens))]);
        }

        $like = '%'.addcslashes($term, '%_\\').'%';

        return $query->where(fn (Builder $inner) => $inner->where('search_title', 'like', $like)->orWhere('search_lead', 'like', $like));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function tag(string $slug, int $page, string $locale, string $path): ?array
    {
        $tag = Tag::query()->where($locale === 'en' ? 'slug_en' : 'slug', $slug)->first();
        if ($tag === null) {
            return null;
        }

        $name = (string) $tag->getTranslation('name', $locale, false) ?: (string) $tag->getTranslation('name', 'fa', false);

        return $this->listing(
            $this->presenter->baseQuery($this->visibleIds(), $locale)->whereHas('tags', fn (Builder $query) => $query->whereKey($tag->id))->orderByDesc('published_at'),
            $page, $locale, $path,
            "tag:{$tag->id}:{$locale}:{$page}",
        ) + [
            'alternates' => [
                'fa' => url('/tag/'.rawurlencode($tag->slug)),
                'en' => $tag->slug_en !== null && $tag->slug_en !== '' ? url('/en/tag/'.rawurlencode($tag->slug_en)) : null,
            ],
            'kind' => 'tag', 'heading' => $name, 'description' => '', 'subcategories' => [], 'parent' => null, 'price_table' => [], 'ad' => null];
    }

    /**
     * صفحه‌ی نویسنده؛ فقط اگر نام کاربری دارد و کارمند فعال است.
     *
     * @return array<string, mixed>|null
     */
    public function author(string $username, int $page, string $locale, string $path): ?array
    {
        $author = User::query()->where('username', User::normalizeUsername($username))->where('is_active', true)->first(['id', 'name']);
        if ($author === null) {
            return null;
        }

        $query = $this->presenter->baseQuery($this->visibleIds(), $locale)->where('author_id', $author->id)->orderByDesc('published_at');
        // نویسنده‌ای که خبر منتشرشده ندارد صفحه‌ی خالی نمی‌گیرد (۴۰۴) تا فهرست کارمندان لو نرود
        if (! (clone $query)->exists()) {
            return null;
        }

        return $this->listing($query, $page, $locale, $path, "author:{$author->id}:{$locale}:{$page}")
            + ['kind' => 'author', 'heading' => $author->name, 'description' => '', 'subcategories' => [], 'parent' => null, 'price_table' => [], 'ad' => null];
    }

    /**
     * «ذخیره‌های من»: خبرهای ذخیره‌شده‌ی عضو که هنوز قابل‌نمایش‌اند. مخصوص هر کاربر است، پس کش نمی‌شود.
     *
     * @return array<string, mixed>
     */
    public function saved(User $user, int $page, string $locale, string $path): array
    {
        $query = $this->presenter->baseQuery($this->visibleIds(), $locale)
            ->whereIn('news.id', Bookmark::query()->where('user_id', $user->id)->select('news_id'))
            ->orderByDesc('published_at');

        return $this->shape($query->paginate(self::PER_PAGE, ['*'], 'page', $page), $locale, $path, []) + [
            'kind' => 'saved',
            'heading' => $locale === 'en' ? 'Saved' : 'ذخیره‌های من',
            'description' => '',
            'subcategories' => [],
            'parent' => null,
            'price_table' => [],
            'ad' => null,
        ];
    }

    /**
     * چندرسانه‌ای: ویدیو، پادکست و اینفوگرافی با فیلتر نوع (نوع نامعتبر = همه).
     *
     * @return array<string, mixed>
     */
    public function multimedia(?string $type, int $page, string $locale, string $path): array
    {
        $types = array_map(fn (NewsType $case): string => $case->value, array_filter(NewsType::cases(), fn (NewsType $case): bool => $case !== NewsType::Text));
        $type = in_array($type, $types, true) ? $type : null;

        $query = $this->presenter->baseQuery($this->visibleIds(), $locale)
            ->when($type !== null, fn (Builder $inner) => $inner->where('type', $type), fn (Builder $inner) => $inner->where('type', '!=', NewsType::Text->value))
            ->orderByDesc('published_at');

        $labels = $locale === 'en'
            ? ['video' => 'Video', 'podcast' => 'Podcast', 'infographic' => 'Infographic']
            : ['video' => 'ویدیو', 'podcast' => 'پادکست', 'infographic' => 'اینفوگرافی'];
        $filters = [['label' => $locale === 'en' ? 'All' : 'همه', 'url' => $path, 'active' => $type === null]];
        foreach ($types as $value) {
            $filters[] = ['label' => $labels[$value], 'url' => $path.'?type='.$value, 'active' => $type === $value];
        }

        return $this->listing($query, $page, $locale, $path, "multimedia:{$type}:{$locale}:{$page}", $type === null ? [] : ['type' => $type]) + [
            'kind' => 'multimedia',
            'heading' => $locale === 'en' ? 'Multimedia' : 'چندرسانه‌ای',
            'description' => '',
            'subcategories' => [],
            'parent' => null,
            'price_table' => [],
            'ad' => null,
            'filters' => $filters,
        ];
    }

    /**
     * جستجو با Laravel Scout (درایور database در توسعه، Meilisearch با env). نتیجه کش نمی‌شود.
     *
     * @return array<string, mixed>
     */
    public function search(string $term, int $page, string $locale, string $path): array
    {
        $term = trim(mb_substr($term, 0, 100));
        $visible = $this->visibleIds();

        $paginator = match (true) {
            mb_strlen($term) < 2 => null,
            // درایور database: ایندکس FULLTEXT روی تیتر و لید (سریع)؛ Meilisearch و بقیه از Scout
            config('scout.driver') === 'database' => $this->databaseSearch($term, $visible, $locale)->paginate(self::PER_PAGE, ['*'], 'page', $page),
            default => News::search($term)
                ->query(fn (Builder $query) => $this->presenter->decorate($query, $visible, $locale)->orderByDesc('published_at'))
                ->paginate(self::PER_PAGE, 'page', $page),
        };

        return $this->shape($paginator, $locale, $path, ['q' => $term]) + [
            'kind' => 'search',
            'heading' => $term,
            'description' => '',
            'subcategories' => [],
            'parent' => null,
            'price_table' => [],
            'ad' => null,
            'query' => $term,
        ];
    }

    /**
     * آرشیو یک روز (YYYY-MM-DD)؛ نسخه‌ی فارسی شمسی و نسخه‌ی انگلیسی میلادی است. تاریخ نامعتبر یا آینده به امروز برمی‌گردد.
     *
     * @return array<string, mixed>
     */
    public function archive(?string $date, int $page, string $locale, string $path): array
    {
        $day = $locale === 'en' ? $this->parseGregorianDay($date) : $this->parseJalaliDay($date);
        // copy: Carbon قابل‌تغییر است و بدون آن شروع و پایان روز یک شیء می‌شدند
        [$start, $end] = [$day->copy()->startOfDay(), $day->copy()->endOfDay()];

        $listing = $this->listing(
            $this->presenter->baseQuery($this->visibleIds(), $locale)->whereBetween('published_at', [$start, $end])->orderByDesc('published_at'),
            $page, $locale, $path,
            'archive:'.$start->format('Ymd').":{$locale}:{$page}",
            ['date' => $locale === 'en' ? $day->format('Y-m-d') : $this->jalaliString($day)],
        );

        $jalali = Jalalian::fromCarbon($day);
        $gregorian = $locale === 'en';

        return $listing + [
            'kind' => 'archive',
            'heading' => $gregorian ? $day->format('F j, Y') : PersianFormat::date($day, 'j F Y'),
            'description' => '',
            'subcategories' => [],
            'parent' => null,
            'price_table' => [],
            'ad' => null,
            'archive' => [
                'calendar' => $gregorian ? 'gregorian' : 'jalali',
                'year' => $gregorian ? $day->year : $jalali->getYear(),
                'month' => $gregorian ? $day->month : $jalali->getMonth(),
                'day' => $gregorian ? $day->day : $jalali->getDay(),
                // ساخت روز سی‌ام اسفند تنها در سال کبیسه معتبر است.
                'leap_year' => ! $gregorian && $this->jalaliIsLeap($jalali->getYear()),
                'current_year' => $gregorian ? MutableCarbon::now()->year : Jalalian::now()->getYear(),
                'months' => $gregorian
                    ? ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December']
                    : ['فروردین', 'اردیبهشت', 'خرداد', 'تیر', 'مرداد', 'شهریور', 'مهر', 'آبان', 'آذر', 'دی', 'بهمن', 'اسفند'],
            ],
        ];
    }

    /** تاریخ شمسی ورودی را به روز میلادی (ساعت صفر منطقه‌ی برنامه) تبدیل می‌کند */
    private function parseJalaliDay(?string $date): MutableCarbon
    {
        $today = MutableCarbon::now()->startOfDay();

        if ($date === null || preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m) !== 1) {
            return $today;
        }

        try {
            $parsed = (new Jalalian((int) $m[1], (int) $m[2], (int) $m[3]))->toCarbon()->setTimezone(config('app.timezone'))->startOfDay();
        } catch (\Throwable) {
            return $today;
        }

        return $parsed->isFuture() ? $today : $parsed;
    }

    /** تاریخ میلادی ورودی (نسخه‌ی انگلیسی)؛ نامعتبر یا آینده به امروز برمی‌گردد */
    private function parseGregorianDay(?string $date): MutableCarbon
    {
        $today = MutableCarbon::now()->startOfDay();

        if ($date === null || preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})$/', $date, $m) !== 1 || ! checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $today;
        }

        $parsed = MutableCarbon::create((int) $m[1], (int) $m[2], (int) $m[3])->startOfDay();

        return $parsed->isFuture() ? $today : $parsed;
    }

    private function jalaliString(MutableCarbon $day): string
    {
        return Jalalian::fromCarbon($day)->format('Y-m-d');
    }

    /** سال کبیسه ۳۰ روز در اسفند دارد؛ اعتبار روز سی‌ام را خود کتابخانه تعیین می‌کند. */
    private function jalaliIsLeap(int $year): bool
    {
        try {
            new Jalalian($year, 12, 30);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * فهرست صفحه‌بندی‌شده‌ی کارت‌ها.
     *
     * @param  Builder<News>  $query
     * @param  array<string, string>  $extraQuery
     * @return array<string, mixed>
     */
    private function listing(Builder $query, int $page, string $locale, string $path, string $cacheName, array $extraQuery = []): array
    {
        // صفحه‌ی فهرست با نسخه‌ی گروه خبر (و دسته) کش می‌شود؛ هر تغییر خبر یا برچسب کش را بی‌اثر می‌کند
        $name = $cacheName.':'.$this->cache->version(SiteCache::GROUP_CATEGORIES);

        /** @var array<string, mixed> */
        return $this->cache->remember(SiteCache::GROUP_NEWS, $name, self::CACHE_TTL, function () use ($query, $page, $locale, $path, $extraQuery): array {
            return $this->shape($query->paginate(self::PER_PAGE, ['*'], 'page', $page), $locale, $path, $extraQuery);
        });
    }

    /**
     * @param  LengthAwarePaginator<int, News>|null  $paginator
     * @param  array<string, string>  $query
     * @return array{items: list<array<string, mixed>>, pagination: array{current: int, last: int, total: int, pages: list<array{n: int, url: string}>, prev: string|null, next: string|null}}
     */
    private function shape(?LengthAwarePaginator $paginator, string $locale, string $path, array $query): array
    {
        if ($paginator === null) {
            return ['items' => [], 'pagination' => ['current' => 1, 'last' => 1, 'total' => 0, 'pages' => [], 'prev' => null, 'next' => null]];
        }

        $url = fn (int $n): string => $path.'?'.http_build_query($query + ($n > 1 ? ['page' => $n] : []));
        $current = $paginator->currentPage();
        $last = $paginator->lastPage();
        $pages = [];
        // پنجره‌ی ۲ صفحه به هر طرف صفحه‌ی فعلی
        foreach (range(max(1, $current - 2), min($last, $current + 2)) as $n) {
            $pages[] = ['n' => $n, 'url' => rtrim($url($n), '?')];
        }

        return [
            'items' => $this->presenter->cards($paginator->items(), $locale),
            'pagination' => [
                'current' => $current,
                'last' => $last,
                'total' => $paginator->total(),
                'pages' => $pages,
                'prev' => $current > 1 ? rtrim($url($current - 1), '?') : null,
                'next' => $current < $last ? rtrim($url($current + 1), '?') : null,
            ],
        ];
    }

    private function isEconomy(Category $category): bool
    {
        $root = $category->parent ?? $category;

        return in_array((string) $root->getTranslation('slug', 'fa', false), self::ECONOMY_SLUGS, true)
            || in_array((string) $root->getTranslation('slug', 'en', false), self::ECONOMY_SLUGS, true);
    }

    /**
     * تبلیغ (تصویری یا کدی) یک جایگاه.
     *
     * @return array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, src?: string}|null
     */
    private function ad(string $key): ?array
    {
        /** @var array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, src?: string}|false $ad */
        $ad = $this->cache->remember(SiteCache::GROUP_ADS, 'slot:'.$key, 60, function () use ($key): array|false {
            $slot = AdSlot::query()->live()->where('key', $key)->first();

            return $slot === null ? false : ($this->ads->fromSlot($slot) ?? false);
        });

        return $ad === false ? null : $ad;
    }

    private function text(Category $model, string $field, string $locale): string
    {
        $value = (string) $model->getTranslation($field, $locale, false);

        return $value !== '' ? $value : (string) $model->getTranslation($field, 'fa', false);
    }

    private function prefix(string $locale): string
    {
        return $locale === 'en' ? '/en' : '';
    }
}
