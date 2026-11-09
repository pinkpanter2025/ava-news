<?php

namespace App\Services\Seo;

use App\Services\FeatureService;
use App\Services\SettingService;
use App\Support\PersianFormat;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * متای سئوی هر صفحه (title، description، canonical، robots، Open Graph، Twitter، hreflang، فید).
 *
 * کنترلرها فقط «نوع صفحه» و داده‌ی خامش را با set() ثبت می‌کنند؛ قالب‌ها (الگوهای مدیر)، مقدارهای پیش‌فرض و
 * قاعده‌ی noindex اینجا اعمال می‌شود تا یک جا بماند و هر صفحه‌ی جدید خودبه‌خود متای کامل بگیرد.
 */
class PageMeta
{
    /** الگوی پیش‌فرض هر نوع صفحه؛ مدیر از «بهینه‌ساز سئو ← الگوی متا» عوضشان می‌کند */
    public const DEFAULT_TEMPLATES = [
        'home' => ['title' => '{site} | {tagline}', 'description' => '{description}'],
        'article' => ['title' => '{title} | {site}', 'description' => '{description}'],
        'category' => ['title' => '{title} | {site}', 'description' => '{description}'],
        'tag' => ['title' => '{title} | {site}', 'description' => '{description}'],
        'author' => ['title' => '{title} | {site}', 'description' => '{description}'],
        'page' => ['title' => '{title} | {site}', 'description' => '{description}'],
    ];

    /** از این شماره‌ی صفحه به بعد، فهرست‌ها noindex می‌شوند (صفحه‌ی عمیق ارزش ایندکس ندارد) */
    public const DEEP_PAGE_DEFAULT = 4;

    public const TEMPLATES_KEY = 'seo_templates';

    public const DEEP_PAGE_KEY = 'seo_deep_page_from';

    private const DESCRIPTION_LIMIT = 200;

    /** مسیرهایی که ایندکس نمی‌شوند: جستجو، بخش عضو، فرم‌های ورود و لینک‌های امضاشده */
    private const NOINDEX_PATHS = [
        'search', 'en/search', 'profile', 'en/profile', 'saved', 'en/saved',
        'login', 'register', 'forgot-password', 'reset-password/*', 'email/*', 'user/*', 'two-factor-challenge',
        'newsletter/confirm/*', 'en/newsletter/confirm/*', 'newsletter/unsubscribe/*', 'captcha/*',
    ];

    /** صفحه‌هایی که هر دو نسخه‌ی زبان را با همان مسیر دارند (hreflang ساده) */
    private const MIRRORED_PATHS = ['multimedia', 'contact', 'newsletter'];

    public function __construct(
        private readonly SeoContext $context,
        private readonly SiteIdentity $identity,
        private readonly SettingService $settings,
        private readonly FeatureService $features,
    ) {}

    /**
     * ثبت متای صفحه از طرف کنترلر.
     *
     * کلیدها: kind، tokens (title/description/category)، explicit_title، explicit_description، canonical، alternates،
     * image، article، feed_category، noindex.
     *
     * @param  array<string, mixed>  $meta
     */
    public function set(array $meta): void
    {
        $this->context->setMeta($meta);
    }

    /**
     * الگوهای فعلی (پیش‌فرض + انتخاب مدیر).
     *
     * @return array<string, array{title: string, description: string}>
     */
    public function templates(): array
    {
        $saved = $this->settings->get(self::TEMPLATES_KEY);
        $templates = self::DEFAULT_TEMPLATES;

        if (is_array($saved)) {
            foreach (self::DEFAULT_TEMPLATES as $kind => $defaults) {
                foreach (['title', 'description'] as $field) {
                    $value = $saved[$kind][$field] ?? null;
                    if (is_string($value) && trim($value) !== '') {
                        $templates[$kind][$field] = trim($value);
                    }
                }
            }
        }

        return $templates;
    }

    public function deepPageFrom(): int
    {
        return max(2, (int) $this->settings->get(self::DEEP_PAGE_KEY, self::DEEP_PAGE_DEFAULT));
    }

    /**
     * جایگزینی نشانه‌های الگو ({title}، {site}، {tagline}، {description}، {category}).
     *
     * @param  array<string, string>  $tokens
     */
    public function render(string $template, array $tokens): string
    {
        $replacements = [];
        foreach ($tokens as $name => $value) {
            $replacements['{'.$name.'}'] = $value;
        }
        $text = strtr($template, $replacements);
        // نشانه‌ی خالی (مثل شعار ننوشته) نباید جداکننده‌ی آویزان بگذارد
        $text = (string) preg_replace('/\{[a-z_]+\}/', '', $text);

        return trim($text, " \t|-–—");
    }

    /**
     * متای نهایی صفحه برای prop مشترک Inertia.
     *
     * @return array<string, mixed>
     */
    public function resolve(Request $request): array
    {
        $meta = $this->context->meta();
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';
        $site = $this->identity->name($locale);
        $tagline = $this->identity->tagline($locale);
        $kind = is_string($meta['kind'] ?? null) ? $meta['kind'] : null;
        /** @var array<string, string> $tokens */
        $tokens = is_array($meta['tokens'] ?? null) ? $meta['tokens'] : [];
        $tokens += ['site' => $site, 'tagline' => $tagline, 'title' => '', 'description' => $tagline, 'category' => ''];
        $page = max(1, min(1000, (int) $request->query('page', 1)));
        $template = $kind !== null ? ($this->templates()[$kind] ?? null) : null;

        $title = null;
        if (is_string($meta['explicit_title'] ?? null) && trim($meta['explicit_title']) !== '') {
            $title = trim($meta['explicit_title']);
        } elseif ($template !== null) {
            $title = $this->render($template['title'], $tokens);
        }
        // صفحه‌های بعدی یک فهرست باید عنوان متفاوت داشته باشند
        if ($title !== null && $page > 1) {
            $title .= $locale === 'en' ? " - Page {$page}" : ' - صفحه '.PersianFormat::number($page);
        }

        $description = is_string($meta['explicit_description'] ?? null) && trim($meta['explicit_description']) !== ''
            ? trim($meta['explicit_description'])
            : ($template !== null ? $this->render($template['description'], $tokens) : $tokens['description']);

        $deepPage = $kind !== null && in_array($kind, ['category', 'tag', 'author'], true) && $page >= $this->deepPageFrom();
        $noindex = ($meta['noindex'] ?? false) === true || $deepPage || $request->is(...self::NOINDEX_PATHS);

        return [
            'title' => $title,
            'description' => $this->clean($description !== '' ? $description : $tagline),
            'canonical' => is_string($meta['canonical'] ?? null) ? $meta['canonical'] : $this->canonical($request, $page),
            // follow می‌ماند تا اعتبار لینک‌ها به صفحه‌های اصلی برسد
            'robots' => $noindex ? 'noindex,follow' : 'index,follow,max-image-preview:large',
            'type' => ($meta['type'] ?? 'website') === 'article' ? 'article' : 'website',
            'site_name' => $site,
            'locale' => $locale === 'en' ? 'en_US' : 'fa_IR',
            'locale_alternate' => $locale === 'en' ? 'fa_IR' : 'en_US',
            'image' => $this->image($meta['image'] ?? null, $title ?? $site),
            'alternates' => $this->alternates($meta['alternates'] ?? null, $request),
            'feeds' => $this->feeds($locale, $site, $meta['feed_category'] ?? null),
            'article' => is_array($meta['article'] ?? null) ? $meta['article'] : null,
        ];
    }

    /** توضیح پیش‌فرض خودکار برای صفحه‌هایی که متن توضیح ندارند (دسته، برچسب، نویسنده) */
    public function defaultDescription(string $kind, string $title, string $locale): string
    {
        $site = $this->identity->name($locale);

        return match ($kind) {
            'author' => $locale === 'en' ? "Articles by {$title} on {$site}." : "مطالب {$title} در {$site}.",
            'tag' => $locale === 'en' ? "Latest news and articles tagged {$title} on {$site}." : "آخرین اخبار و مطالب با برچسب {$title} در {$site}.",
            default => $locale === 'en' ? "Latest {$title} news, reports and analysis on {$site}." : "آخرین اخبار، گزارش‌ها و تحلیل‌های {$title} در {$site}.",
        };
    }

    private function canonical(Request $request, int $page): string
    {
        $path = trim($request->path(), '/');
        $url = url($path === '' ? '/' : $path);

        return $page > 1 ? $url.'?page='.$page : $url;
    }

    /**
     * hreflang: مقدار کنترلر، وگرنه برای صفحه‌های آینه‌ای (تماس، چندرسانه‌ای، خبرنامه) از روی مسیر.
     *
     * @return array{fa: string, en: string, default: string}|null
     */
    private function alternates(mixed $given, Request $request): ?array
    {
        if (is_array($given) && is_string($given['fa'] ?? null) && is_string($given['en'] ?? null) && $given['en'] !== '') {
            return ['fa' => $given['fa'], 'en' => $given['en'], 'default' => $given['fa']];
        }

        $path = trim($request->path(), '/');
        $bare = Str::startsWith($path, 'en/') ? substr($path, 3) : $path;
        if (in_array($bare, self::MIRRORED_PATHS, true)) {
            return ['fa' => url('/'.$bare), 'en' => url('/en/'.$bare), 'default' => url('/'.$bare)];
        }

        return null;
    }

    /**
     * تصویر اشتراک‌گذاری: تصویر خود صفحه، وگرنه تصویر پیش‌فرض تنظیمات (یا لوگو).
     *
     * @return array{url: string, width: int|null, height: int|null, alt: string}|null
     */
    private function image(mixed $given, string $alt): ?array
    {
        if (is_array($given) && is_string($given['url'] ?? null) && $given['url'] !== '') {
            return [
                'url' => $this->identity->absolute($given['url']),
                'width' => isset($given['width']) ? (int) $given['width'] : null,
                'height' => isset($given['height']) ? (int) $given['height'] : null,
                'alt' => is_string($given['alt'] ?? null) && $given['alt'] !== '' ? $given['alt'] : $alt,
            ];
        }

        $default = $this->identity->defaultImageUrl();

        return $default === null ? null : ['url' => $default, 'width' => null, 'height' => null, 'alt' => $alt];
    }

    /**
     * فیدهای قابل کشف خودکار (autodiscovery).
     *
     * @return list<array{title: string, href: string}>
     */
    private function feeds(string $locale, string $site, mixed $categorySlug): array
    {
        if (! $this->features->isEnabled('site_rss')) {
            return [];
        }

        $prefix = $locale === 'en' ? '/en' : '';
        $feeds = [['title' => $site, 'href' => url($prefix.'/rss.xml')]];
        if (is_array($categorySlug) && is_string($categorySlug['slug'] ?? null)) {
            $feeds[] = ['title' => $site.' - '.(string) ($categorySlug['name'] ?? ''), 'href' => url($prefix.'/rss/category/'.rawurlencode($categorySlug['slug']).'.xml')];
        }

        return $feeds;
    }

    /** متن توضیح: بدون تگ، یک‌خطی و کوتاه */
    private function clean(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', strip_tags(html_entity_decode($text))));

        return Str::limit($text, self::DESCRIPTION_LIMIT, '…');
    }
}
