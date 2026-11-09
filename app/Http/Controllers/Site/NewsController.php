<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Captcha\CaptchaService;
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
    public function __construct(private readonly ArticlePageData $pages, private readonly SeoContext $seo, private readonly StructuredData $structured) {}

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

        return Inertia::render('site/news/show', $props + [
            'captcha' => $request->user() === null && app(CaptchaService::class)->isEnabled(),
        ]);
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
