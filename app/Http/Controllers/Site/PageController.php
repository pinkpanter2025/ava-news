<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Page;
use App\Services\Cache\SiteCache;
use App\Services\Captcha\CaptchaService;
use App\Services\Seo\PageMeta;
use App\Services\Seo\SeoContext;
use App\Services\Seo\StructuredData;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌های ثابت: /page/{slug} (فقط صفحه‌ی فعال و حذف‌نشده) */
class PageController extends Controller
{
    private const TTL = 600;

    public function show(SiteCache $cache, SeoContext $seo, StructuredData $structured, PageMeta $meta, CaptchaService $captcha, string $slug): Response
    {
        $locale = app()->getLocale() === 'en' ? 'en' : 'fa';

        /** @var array{title: string, body: string, description: string, seo_title: string, show_contact_form: bool, canonical: string, alternates: array{fa: string, en: string|null}}|false $page */
        $page = $cache->remember(SiteCache::GROUP_PAGES, "show:{$locale}:{$slug}", self::TTL, function () use ($locale, $slug) {
            $model = Page::query()->where($locale === 'en' ? 'slug_en' : 'slug_fa', $slug)->where('is_active', true)->first();
            if ($model === null) {
                return false;
            }

            $text = fn (string $field): string => (string) ($model->getTranslation($field, $locale, false) ?: $model->getTranslation($field, 'fa', false));

            return [
                'title' => $text('title'),
                'body' => $text('body'),
                'description' => $text('seo_description'),
                // عنوان اختصاصی سئوی صفحه فقط به زبان همان نسخه
                'seo_title' => (string) $model->getTranslation('seo_title', $locale, false),
                'show_contact_form' => (bool) $model->show_contact_form,
                'canonical' => url(($locale === 'en' ? '/en' : '').'/page/'.rawurlencode($slug)),
                // نسخه‌ی انگلیسی فقط با نامک انگلیسی هست
                'alternates' => [
                    'fa' => url('/page/'.rawurlencode((string) $model->slug_fa)),
                    'en' => (string) $model->slug_en !== '' ? url('/en/page/'.rawurlencode((string) $model->slug_en)) : null,
                ],
            ];
        });

        abort_if($page === false, 404);
        $seo->addJsonLd(...$structured->breadcrumb([
            ['name' => $locale === 'en' ? 'Home' : 'خانه', 'url' => $locale === 'en' ? '/en' : '/'],
            ['name' => $page['title'], 'url' => $page['canonical']],
        ]));

        $meta->set([
            'kind' => 'page',
            'tokens' => ['title' => $page['title'], 'description' => $page['description'] !== '' ? $page['description'] : Str::limit(strip_tags($page['body']), 200)],
            'explicit_title' => $page['seo_title'],
            'canonical' => $page['canonical'],
            'alternates' => $page['alternates'],
        ]);

        // وضعیت کپچا زنده است (مخصوص تنظیمات فعلی)، پس داخل کش صفحه نیست
        return Inertia::render('site/page', $page + ['captcha' => $captcha->isEnabled()]);
    }
}
