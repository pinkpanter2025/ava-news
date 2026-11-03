<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Captcha\CaptchaService;
use App\Services\Site\ArticlePageData;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌ی تکی خبر: /news/{id}/{slug} و لینک کوتاه /n/{id} */
class NewsController extends Controller
{
    public function __construct(private readonly ArticlePageData $pages) {}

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
        return Inertia::render('site/news/show', $this->pages->forNews($news, $locale, $request) + [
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
