<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\News;
use App\Services\Captcha\CaptchaService;
use App\Services\Seo\PageMeta;
use App\Services\Seo\SeoContext;
use App\Services\Seo\StructuredData;
use App\Services\Site\ArticlePageData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌ی تکی خبر: /news/{id}/{slug} و لینک کوتاه /n/{id} */
class NewsController extends Controller
{
    public function __construct(private readonly ArticlePageData $pages, private readonly SeoContext $seo, private readonly StructuredData $structured, private readonly PageMeta $meta) {}

    public function show(Request $request, int $id, string $slug): Response|RedirectResponse
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';
        $news = $this->pages->find($id, $locale);
        abort_if($news === null, 404);

        // نامک قدیمی یا نادرست به نامک درست ریدایرکت دائمی می‌شود (شناسه منبع حقیقت است)
        if ($slug !== $this->pages->canonicalSlug($news, $locale)) {
            return redirect(($locale === 'en' ? '/en' : '').$news->publicPath($locale), 301);
        }

        // کپچا فقط برای مهمان لازم است؛ سمت مرورگر هم با همین پرچم نمایش داده می‌شود
        $props = $this->pages->forNews($news, $locale, $request);
        $article = $props['article'];
        $this->seo->addJsonLd(
            ...$this->structured->article($news, $article, $locale),
            ...$this->structured->breadcrumb(array_values([...$article['breadcrumb'], ['name' => $article['title'], 'url' => $article['canonical']]])),
        );

        $this->meta->set($this->articleMeta($news, $article, $props['alternates'], $locale));

        return Inertia::render('site/news/show', $props + [
            'captcha' => $request->user() === null && app(CaptchaService::class)->isEnabled(),
        ]);
    }

    /**
     * متای صفحه‌ی خبر: عنوان و توضیح اختصاصی سئوی خبر (اگر نوشته شده) بر الگوی عمومی مقدم است.
     *
     * @param  array<string, mixed>  $article
     * @param  array{fa: string, en: string|null}  $alternates
     * @return array<string, mixed>
     */
    private function articleMeta(News $news, array $article, array $alternates, string $locale): array
    {
        $image = $article['image'] ?? null;

        return [
            'kind' => 'article',
            'type' => 'article',
            'tokens' => [
                'title' => (string) $article['title'],
                'description' => (string) ($article['lead'] ?? ''),
                'category' => is_array($article['category'] ?? null) ? (string) $article['category']['name'] : '',
            ],
            // فقط متن همان زبان؛ برگشت به فارسی در صفحه‌ی انگلیسی توضیح غلط می‌سازد
            'explicit_title' => (string) $news->getTranslation('seo_title', $locale, false),
            'explicit_description' => (string) $news->getTranslation('seo_description', $locale, false),
            'canonical' => (string) $article['canonical'],
            'alternates' => $alternates,
            'image' => is_array($image) ? ['url' => (string) $article['og_image'], 'width' => $image['width'], 'height' => $image['height'], 'alt' => $image['alt']] : null,
            'article' => [
                'published' => $news->published_at?->toIso8601String(),
                'modified' => ($news->updated_at ?? $news->published_at)?->toIso8601String(),
                'section' => is_array($article['category'] ?? null) ? (string) $article['category']['name'] : null,
                'author' => is_array($article['author'] ?? null) ? (string) $article['author']['name'] : null,
                'tags' => array_map(fn (array $tag): string => (string) $tag['name'], (array) ($article['tags'] ?? [])),
            ],
        ];
    }

    /** لینک کوتاه فقط به آدرس کامل ریدایرکت می‌کند */
    public function short(int $id): RedirectResponse
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';
        $news = $this->pages->find($id, $locale);
        abort_if($news === null, 404);

        return redirect(($locale === 'en' ? '/en' : '').$news->publicPath($locale), 301);
    }
}
