<?php

namespace App\Http\Middleware;

use App\Services\Cache\PageCache;
use App\Services\FeatureService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * کش کامل پاسخ صفحه‌های عمومی برای مهمان‌ها (HTML و پاسخ JSON ناوبری Inertia، جدا از هم).
 *
 * مهم‌ترین حفاظت‌ها:
 * - فقط GET مهمان: عضو واردشده، کارمند و نشست پنل هرگز کش نمی‌خوانند و نمی‌نویسند؛
 * - فقط پاسخ ۲۰۰ بدون پیام فلش/خطای فرم (بعد از ارسال ناموفق فرم) ذخیره می‌شود؛
 * - کوکی‌ها هرگز ذخیره نمی‌شوند (فقط Content-Type/Vary/X-Inertia)؛ کوکی هر بازدیدکننده از لایه‌های بیرونی می‌آید؛
 * - کلید شامل حالت تیره/روشن (کوکی appearance) است چون HTML اولیه با آن فرق می‌کند؛
 * - صفحه‌ای که داده‌ی مخصوص بازدیدکننده دارد خودش PageCache::skip() را صدا می‌زند.
 * این میان‌افزار بعد از TrackVisit قرار می‌گیرد تا بازدید حتی با پاسخ کش‌شده شمرده شود.
 */
class CacheGuestPage
{
    /** فقط این پارامترها محتوای صفحه را عوض می‌کنند؛ بقیه (مثل utm_*) از کلید حذف می‌شوند تا کش بی‌دلیل تکه‌تکه نشود */
    private const KEY_PARAMS = ['page', 'type', 'date'];

    public function __construct(private readonly FeatureService $features) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->cacheable($request)) {
            return $next($request);
        }

        $key = $this->key($request);
        $hit = Cache::get($key);
        if (is_array($hit) && isset($hit['content'], $hit['headers'])) {
            $content = (string) $hit['content'];
            // CSP این درخواست nonce تازه دارد؛ nonce ذخیره‌شده در HTML کش‌شده با آن عوض می‌شود وگرنه اسکریپت‌ها بسته می‌شوند
            $stored = (string) ($hit['nonce'] ?? '');
            if ($stored !== '') {
                $content = str_replace('nonce="'.$stored.'"', 'nonce="'.Vite::cspNonce().'"', $content);
            }

            return response($content, 200, (array) $hit['headers'] + ['X-Page-Cache' => 'HIT']);
        }

        $response = $next($request);

        if ($this->storable($request, $response)) {
            Cache::put($key, [
                'content' => (string) $response->getContent(),
                'nonce' => (string) Vite::cspNonce(),
                'headers' => array_filter([
                    'Content-Type' => $response->headers->get('Content-Type'),
                    'Vary' => $response->headers->get('Vary'),
                    'X-Inertia' => $response->headers->get('X-Inertia'),
                ]),
            ], PageCache::TTL);
            $response->headers->set('X-Page-Cache', 'MISS');
        } else {
            $response->headers->set('X-Page-Cache', 'BYPASS');
        }

        return $response;
    }

    private function cacheable(Request $request): bool
    {
        if (! $request->isMethod('GET') || ! $this->features->isEnabled('page_cache')) {
            return false;
        }

        // بارگذاری جزئی Inertia پاسخ ناقص است و نباید جای صفحه‌ی کامل بنشیند
        if ($request->headers->has('X-Inertia-Partial-Component') || $request->headers->has('X-Inertia-Partial-Data')) {
            return false;
        }

        if ($request->user() !== null || Auth::guard('admin')->check()) {
            return false;
        }

        return ! $this->hasFlashedState($request);
    }

    /** بعد از ارسال فرم (خطای اعتبارسنجی، پیام موفقیت) صفحه‌ی ریدایرکت‌شده مخصوص همان بازدیدکننده است */
    private function hasFlashedState(Request $request): bool
    {
        if (! $request->hasSession()) {
            return false;
        }
        $session = $request->session();

        return $session->has('errors') || (array) $session->get('_flash.old', []) !== [];
    }

    private function storable(Request $request, Response $response): bool
    {
        if ($response->getStatusCode() !== 200 || $request->attributes->get(PageCache::SKIP_ATTRIBUTE) === true) {
            return false;
        }

        $type = (string) $response->headers->get('Content-Type');

        return str_contains($type, 'text/html') || str_contains($type, 'application/json');
    }

    private function key(Request $request): string
    {
        $params = [];
        foreach (self::KEY_PARAMS as $name) {
            $value = $request->query($name);
            if (is_string($value) && $value !== '') {
                $params[$name] = $value;
            }
        }

        $parts = [
            PageCache::version(),
            app()->getLocale(),
            $request->headers->has('X-Inertia') ? 'inertia:'.$request->header('X-Inertia-Version') : 'html',
            // فقط سه مقدار شناخته‌شده؛ مقدار دلخواه کوکی نباید کلیدهای کش را بی‌پایان کند
            in_array($request->cookie('appearance'), ['dark', 'system'], true) ? $request->cookie('appearance') : 'light',
            // دامنه بخشی از canonical و Open Graph است؛ کش میان دو دامنه نباید مشترک شود.
            $request->getHost(),
            $request->getPathInfo(),
            http_build_query($params),
        ];

        return 'ava:pagecache:'.md5(implode('|', array_map('strval', $parts)));
    }
}
