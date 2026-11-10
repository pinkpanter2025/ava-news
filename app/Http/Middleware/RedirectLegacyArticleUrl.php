<?php

namespace App\Http\Middleware;

use App\Models\ImportMapEntry;
use App\Models\News;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * آدرس قدیمی خبر در سایت bartarnews.com از نوع «/?article={شناسه}» بود (سایت تک‌صفحه‌ای).
 * اگر آن دامنه به این سایت اشاره کند، لینک‌های قدیمی (گوگل، شبکه‌های اجتماعی) با ۳۰۱ به آدرس تازه‌ی همان خبر می‌روند.
 * شناسه فقط با جدول نگاشت ورود (import_map) و فقط برای خبر منتشرشده‌ی همین سایت ترجمه می‌شود؛ هر چیز دیگری بی‌اثر است.
 */
class RedirectLegacyArticleUrl
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethod('GET') && $request->path() === '/' && is_string($request->query('article'))) {
            $id = (string) $request->query('article');

            if (preg_match('/^[A-Za-z0-9]{6,20}$/', $id) === 1) {
                $targetId = ImportMapEntry::query()->where('entity', 'news')->where('source_key', $id)->value('target_id');
                $news = $targetId === null ? null : News::query()->published()->whereKey($targetId)->first();

                if ($news !== null) {
                    return redirect($news->publicPath(), 301);
                }
            }
        }

        return $next($request);
    }
}
