<?php

namespace App\Services\Site;

use App\Enums\CommentStatus;
use App\Models\AdSlot;
use App\Models\Bookmark;
use App\Models\Category;
use App\Models\Comment;
use App\Models\News;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Models\Tag;
use App\Models\User;
use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use App\Services\Media\BodyImageEnhancer;
use App\Support\PersianFormat;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * داده‌ی صفحه‌ی تکی خبر.
 *
 * بخش «ثابت» (متن، مسیر صفحه، برچسب‌ها، مرتبط‌ها، ستون کناری) با نسخه‌ی همان خبر کش می‌شود؛
 * نظرها، نظرسنجی (وضعیت رأی همین بازدیدکننده) و تبلیغ هر بار تازه خوانده می‌شوند چون وابسته به زمان و کاربرند.
 */
class ArticlePageData
{
    private const TTL = 300;

    private const RELATED_LIMIT = 3;

    private const SAME_TOPIC_LIMIT = 4;

    private const MOST_VIEWED_LIMIT = 3;

    /** «به‌روزرسانی» فقط وقتی نشان داده می‌شود که ویرایش محتوایی بیش از این مدت بعد از انتشار باشد */
    private const UPDATE_GRACE_MINUTES = 10;

    private const MOST_VIEWED_DAYS = 7;

    public function __construct(
        private readonly SiteCache $cache,
        private readonly FeatureService $features,
        private readonly NewsCardPresenter $presenter,
        private readonly AdPayload $ads,
    ) {}

    /**
     * خبر قابل نمایش (منتشرشده، در دسته‌ی قابل‌نمایش، در زبان درخواستی) یا null.
     * رابطه‌هایی که صفحه لازم دارد همین‌جا یک‌جا بارگذاری می‌شوند.
     */
    public function find(int $id, string $locale): ?News
    {
        $news = News::query()
            ->published()
            ->when($locale === 'en', fn ($query) => $query->where('en_enabled', true))
            ->with(['category.parent', 'author:id,name,username', 'featuredMedia', 'tags'])
            ->find($id);

        $category = $news?->category;

        return $news !== null && $category instanceof Category && $category->isPubliclyVisible() ? $news : null;
    }

    /** نامک درست خبر در یک زبان (برای ریدایرکت ۳۰۱ آدرس قدیمی) */
    public function canonicalSlug(News $news, string $locale): string
    {
        $slug = (string) $news->getTranslation('slug', $locale, false);

        return $slug !== '' ? $slug : (string) $news->getTranslation('slug', 'fa', false);
    }

    /**
     * @return array<string, mixed>
     */
    public function forNews(News $news, string $locale, Request $request): array
    {
        $static = $this->cache->remember(SiteCache::GROUP_NEWS.'.'.$news->id, 'article:'.$locale, self::TTL, fn (): array => $this->staticPart($news, $locale));

        return $static + [
            'poll' => $this->features->isEnabled('polls') ? $this->poll($news, $locale, $request) : null,
            'comments' => $this->features->isEnabled('comments') ? $this->comments($news, $locale) : [],
            'ads' => $this->features->isEnabled('ads') ? $this->sidebarAd() : null,
            // وضعیت ذخیره‌ی همین خبر برای عضو واردشده (مخصوص کاربر، پس کش نمی‌شود)
            'bookmarked' => $request->user() !== null && Bookmark::query()->where('user_id', $request->user()->id)->where('news_id', $news->id)->exists(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function staticPart(News $news, string $locale): array
    {
        $prefix = $this->prefix($locale);
        $visibleIds = array_values(Category::query()->publiclyVisible()->pluck('id')->all());
        $category = $news->category;
        $media = $news->featuredMedia;

        $related = $this->features->isEnabled('related_news')
            ? $this->presenter->baseQuery($visibleIds, $locale)->where('category_id', $news->category_id)->whereKeyNot($news->id)->orderByDesc('published_at')->limit(self::RELATED_LIMIT)->get()
            : [];

        $tagIds = $news->tags->modelKeys();
        $sameTopic = $tagIds === [] ? [] : $this->presenter->baseQuery($visibleIds, $locale)
            ->whereKeyNot($news->id)
            ->whereHas('tags', fn ($query) => $query->whereIn('tags.id', $tagIds))
            ->orderByDesc('published_at')->limit(self::SAME_TOPIC_LIMIT)->get();

        return [
            'article' => [
                'id' => $news->id,
                'title' => $this->text($news, 'title', $locale),
                'kicker' => $this->text($news, 'kicker', $locale),
                'lead' => $this->text($news, 'lead', $locale),
                // متن در ذخیره با لیست سفید پاک‌سازی شده است (ContentSanitizer)
                'body' => app(BodyImageEnhancer::class)->enhance($this->text($news, 'body', $locale)),
                'type' => $news->type->value,
                'breaking' => $news->is_breaking && $news->breaking_until !== null && $news->breaking_until->isFuture(),
                'path' => $prefix.$news->publicPath($locale),
                'short_path' => $prefix.'/n/'.$news->id,
                // آدرس‌های کامل برای canonical، لینک کوتاه، اشتراک و Open Graph
                'canonical' => url($prefix.$news->publicPath($locale)),
                'short_url' => url($prefix.'/n/'.$news->id),
                'og_image' => $media === null ? null : url($media->urlForSize('large')),
                'image' => $media === null ? null : [
                    'src' => $media->urlForSize('large'),
                    'srcset' => $media->srcset(),
                    'alt' => $this->alt($media->getRawOriginal('alt'), $locale) ?: $this->text($news, 'title', $locale),
                    'width' => (int) ($media->sizes['large']['width'] ?? $media->width ?? 1280),
                    'height' => (int) ($media->sizes['large']['height'] ?? $media->height ?? 900),
                ],
                'category' => $category === null ? null : $this->categoryLink($category, $locale),
                'breadcrumb' => $this->breadcrumb($news, $locale),
                'author' => $this->author($news->author, $locale),
                'published' => $this->dateTime($news->published_at, $locale),
                // فقط بعد از «ویرایش محتوایی» خبر منتشرشده (نه بازدید یا وضعیت) و بیش از ۱۰ دقیقه بعد از انتشار؛ با ویژگی news_updated_at
                'updated' => $this->features->isEnabled('news_updated_at') && $this->hasContentUpdate($news)
                    ? $this->dateTime($news->content_updated_at, $locale) : null,
                'views' => $locale === 'fa' ? PersianFormat::number($news->views_count) : number_format($news->views_count),
                'reading_time' => $locale === 'fa' ? PersianFormat::number($news->reading_time) : (string) $news->reading_time,
                'tags' => $news->tags->map(fn (Tag $tag): array => [
                    'name' => $this->tagName($tag, $locale),
                    'url' => $prefix.'/tag/'.rawurlencode($locale === 'en' && $tag->slug_en ? $tag->slug_en : $tag->slug),
                ])->values()->all(),
            ],
            // نسخه‌ی انگلیسی فقط وقتی هست که خبر برای انگلیسی روشن و نامک انگلیسی داشته باشد
            'alternates' => [
                'fa' => url($news->publicPath('fa')),
                'en' => $news->en_enabled && (string) $news->getTranslation('slug', 'en', false) !== '' ? url('/en'.$news->publicPath('en')) : null,
            ],
            'related' => $this->presenter->cards($related, $locale),
            'same_topic' => $this->presenter->cards($sameTopic, $locale),
            'most_viewed' => $this->features->isEnabled('most_viewed')
                ? $this->presenter->cards($this->presenter->topViewed($visibleIds, $locale, now()->subDays(self::MOST_VIEWED_DAYS), self::MOST_VIEWED_LIMIT), $locale)
                : [],
        ];
    }

    /**
     * مسیر صفحه: خانه ‹ دسته‌ی والد ‹ دسته ‹ (خبر).
     *
     * @return list<array{name: string, url: string}>
     */
    private function breadcrumb(News $news, string $locale): array
    {
        $prefix = $this->prefix($locale);
        $crumbs = [['name' => $locale === 'fa' ? 'خانه' : 'Home', 'url' => $prefix === '' ? '/' : $prefix]];
        $category = $news->category;

        if ($category !== null) {
            if ($category->parent !== null) {
                $crumbs[] = $this->categoryLink($category->parent, $locale);
            }
            $crumbs[] = $this->categoryLink($category, $locale);
        }

        return $crumbs;
    }

    /**
     * @return array{name: string, url: string}
     */
    private function categoryLink(Category $category, string $locale): array
    {
        return [
            'name' => $this->text($category, 'name', $locale),
            'url' => $this->prefix($locale).'/category/'.rawurlencode($this->text($category, 'slug', $locale)),
        ];
    }

    /**
     * @return array{name: string, url: string|null}|null
     */
    private function author(?User $author, string $locale): ?array
    {
        if ($author === null) {
            return null;
        }

        return [
            'name' => $author->name,
            'url' => $author->username ? $this->prefix($locale).'/author/'.rawurlencode($author->username) : null,
        ];
    }

    /**
     * نظرهای تأییدشده با پاسخ‌ها (پاسخ رسمی با نام ثابت «پاسخ آوا نیوز»).
     *
     * @return list<array{id: int, name: string, body: string, date: string, staff: bool, replies: list<array{id: int, name: string, body: string, date: string, staff: bool}>}>
     */
    private function comments(News $news, string $locale): array
    {
        // یک کوئری برای همه‌ی نظرهای تأییدشده (با کاربر)، سپس گروه‌بندی پاسخ‌ها در حافظه
        $all = Comment::query()
            ->where('news_id', $news->id)
            ->where('status', CommentStatus::Approved->value)
            ->with('user:id,name')
            ->orderBy('created_at')->orderBy('id')
            ->limit(200)
            ->get();

        $replies = $all->whereNotNull('parent_id')->groupBy('parent_id');
        $rows = [];

        foreach ($all->whereNull('parent_id') as $comment) {
            $rows[] = $this->commentRow($comment, $locale) + [
                'replies' => array_values(array_map(
                    fn (Comment $reply): array => $this->commentRow($reply, $locale),
                    $replies->get($comment->id, collect())->all(),
                )),
            ];
        }

        return $rows;
    }

    /**
     * @return array{id: int, name: string, body: string, date: string, staff: bool}
     */
    private function commentRow(Comment $comment, string $locale): array
    {
        return [
            'id' => $comment->id,
            'name' => $comment->is_staff_reply && $locale === 'en' ? 'Ava News reply' : $comment->displayName(),
            'body' => $comment->body,
            'date' => $locale === 'fa' ? PersianFormat::ago($comment->created_at) : (string) $comment->created_at?->diffForHumans(),
            'staff' => $comment->is_staff_reply,
        ];
    }

    /**
     * نظرسنجی فعالِ همین خبر (در بازه‌ی زمانی) با وضعیت رأی همین بازدیدکننده.
     * نتیجه‌ها فقط بعد از رأی دادن (یا پایان نظرسنجی) برای او فرستاده می‌شود.
     *
     * @return array<string, mixed>|null
     */
    private function poll(News $news, string $locale, Request $request): ?array
    {
        $poll = Poll::query()
            ->where('news_id', $news->id)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->orderByDesc('id')
            ->first();

        if ($poll === null) {
            return null;
        }

        // وضعیت «رأی داده‌ام» و نتیجه مخصوص هر بازدیدکننده است؛ این صفحه در کش کامل صفحه نمی‌نشیند
        PageCache::skip($request);
        $options = $poll->options()->withCount('votes')->orderBy('sort_order')->orderBy('id')->get();
        $voted = PollVote::query()->where('poll_id', $poll->id)->where(function ($query) use ($request): void {
            $request->user() !== null
                ? $query->where('user_id', $request->user()->id)
                : $query->whereNull('user_id')->where('ip', $request->ip());
        })->exists();
        $closed = $poll->ends_at !== null && $poll->ends_at->isPast();
        $showResults = $voted || $closed;
        $total = (int) $options->sum('votes_count');

        return [
            'id' => $poll->id,
            'question' => $this->text($poll, 'question', $locale),
            'voted' => $voted,
            'closed' => $closed,
            'total' => $locale === 'fa' ? PersianFormat::number($total) : (string) $total,
            'options' => $options->map(function ($option) use ($locale, $showResults, $total): array {
                $votes = (int) $option->getAttribute('votes_count');

                return [
                    'id' => $option->id,
                    'title' => $this->text($option, 'title', $locale),
                    'percent' => $showResults
                        ? ($total > 0
                            ? ($locale === 'fa' ? PersianFormat::number(round($votes / $total * 100)) : (string) round($votes / $total * 100))
                            : ($locale === 'fa' ? PersianFormat::number(0) : '0'))
                        : null,
                ];
            })->values()->all(),
        ];
    }

    /**
     * تبلیغ (تصویری یا کدی) ستون کناری خبر.
     *
     * @return array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, src?: string}|null
     */
    private function sidebarAd(): ?array
    {
        /** @var array{type: string, title: string, width: int, height: int, image?: string, url?: string|null, src?: string}|false $ad */
        $ad = $this->cache->remember(SiteCache::GROUP_ADS, 'article-sidebar', 60, function (): array|false {
            $slot = AdSlot::query()->live()->where('key', 'article_sidebar')->first();

            return $slot === null ? false : ($this->ads->fromSlot($slot) ?? false);
        });

        return $ad === false ? null : $ad;
    }

    private function dateTime(?\DateTimeInterface $date, string $locale): string
    {
        if ($date === null) {
            return '';
        }

        $carbon = Carbon::instance($date);

        return $locale === 'fa'
            ? PersianFormat::date($carbon, 'j F Y').' · '.PersianFormat::digits($carbon->format('H:i'))
            : $carbon->format('M j, Y').' · '.$carbon->format('H:i');
    }

    private function tagName(Tag $tag, string $locale): string
    {
        $value = (string) $tag->getTranslation('name', $locale, false);

        return $value !== '' ? $value : (string) $tag->getTranslation('name', 'fa', false);
    }

    private function alt(mixed $raw, string $locale): string
    {
        if (! is_string($raw) || $raw === '') {
            return '';
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? (string) ($decoded[$locale] ?? $decoded['fa'] ?? '') : $raw;
    }

    /** مقدار ترجمه‌شده؛ اگر نسخه‌ی زبان خالی بود به فارسی برمی‌گردد */
    /** آیا خبر بعد از انتشار ویرایش محتوایی شده و فاصله‌اش از انتشار بیش از ۱۰ دقیقه است؟ */
    private function hasContentUpdate(News $news): bool
    {
        return $news->content_updated_at !== null
            && $news->published_at !== null
            && $news->content_updated_at->gt($news->published_at->copy()->addMinutes(self::UPDATE_GRACE_MINUTES));
    }

    private function text(News|Category|Poll|PollOption $model, string $field, string $locale): string
    {
        $value = (string) $model->getTranslation($field, $locale, false);

        return $value !== '' ? $value : (string) $model->getTranslation($field, 'fa', false);
    }

    private function prefix(string $locale): string
    {
        return $locale === 'en' ? '/en' : '';
    }
}
