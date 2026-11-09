<?php

namespace App\Support\Inertia;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Inertia\Ssr\HttpGateway;
use Inertia\Ssr\Response;

/**
 * درگاه SSR با دو بهینه‌سازی.
 *
 * ۱) صفحه‌ی جستجو (noindex و بسته در robots.txt) بدون SSR ساخته می‌شود؛ noindex آن با هدر X-Robots-Tag می‌رود.
 *    چرا: SSR فقط برای سئو و نمایش اول لازم است؛ در تست بار، SSR جستجو حدود ۲۰۰ میلی‌ثانیه به هر درخواست اضافه می‌کرد
 *    و جستجو برخلاف خبر و صفحه‌ی اصلی در کش کامل صفحه نمی‌نشیند (هر عبارت جستجو کلید جدا می‌شد).
 * ۲) قطع‌کن مدار: اگر سرور node در دسترس نباشد، بعد از اولین خطای اتصال تا ۳۰ ثانیه سراغش نمی‌رود و صفحه همان لحظه
 *    سمت مرورگر ساخته می‌شود؛ وگرنه هر درخواست کش‌نشده منتظر اتصال ناموفق می‌ماند و زیر بار صف می‌سازد.
 */
class ResilientSsrGateway extends HttpGateway
{
    private const DOWN_KEY = 'ava:ssr:down-until';

    private const RETRY_SECONDS = 30;

    /** @var array<int, string> هم‌خوان با مسیرهای noindex در PageMeta و RobotsController */
    protected $except = ['search', 'en/search'];

    /** @param  array<string, mixed>  $page */
    public function dispatch(array $page, ?Request $request = null): ?Response
    {
        if ((int) Cache::get(self::DOWN_KEY, 0) > now()->getTimestamp()) {
            return null;
        }

        return parent::dispatch($page, $request);
    }

    /**
     * @param  array<string, mixed>  $page
     * @param  array<string, mixed>|null  $error
     */
    protected function handleSsrFailure(array $page, ?array $error): void
    {
        if (($error['type'] ?? null) === 'connection') {
            Cache::put(self::DOWN_KEY, now()->getTimestamp() + self::RETRY_SECONDS, self::RETRY_SECONDS);
            Log::warning('Inertia SSR server unreachable; rendering client-side for '.self::RETRY_SECONDS.' seconds.');
        }

        parent::handleSsrFailure($page, $error);
    }
}
