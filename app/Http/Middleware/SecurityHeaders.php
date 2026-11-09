<?php

namespace App\Http\Middleware;

use App\Support\NotFoundPage;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * هدرهای امنیتی همه‌ی پاسخ‌ها (فاز ۷).
 *
 * - سایت عمومی: CSP سخت با nonce برای اسکریپت‌ها (Vite و اسکریپت تم داخل صفحه همان nonce را می‌گیرند)؛
 *   داده‌ی صفحه‌ی Inertia و JSON-LD اسکریپت اجرایی نیستند. تبلیغ کدی سند جدا با CSP خودش دارد (AdFrameController).
 * - پنل (Filament/Livewire/Alpine): Alpine به eval و اسکریپت داخل صفحه نیاز دارد؛ پس script-src آزادتر است
 *   ولی object، base، فرم به بیرون و قاب شدن در سایت دیگر بسته است.
 * - همه: nosniff، Referrer-Policy، Permissions-Policy، frame-ancestors؛ HSTS فقط production و https.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $admin = NotFoundPage::isAdminRequest($request);
        // nonce پیش از ساخت صفحه ساخته می‌شود تا تگ‌های Vite آن را بگیرند
        $nonce = $admin ? null : Vite::useCspNonce();

        $response = $next($request);
        $headers = $response->headers;

        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $headers->set('Permissions-Policy', 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()');
        if (! $headers->has('X-Frame-Options')) {
            $headers->set('X-Frame-Options', 'SAMEORIGIN');
        }

        if (config('security.hsts') && $request->isSecure()) {
            $headers->set('Strict-Transport-Security', 'max-age='.(int) config('security.hsts_max_age', 31536000).'; includeSubDomains');
        }

        // پاسخی که CSP خودش را دارد (سند تبلیغ) دست نمی‌خورد
        if (config('security.csp') && ! $headers->has('Content-Security-Policy')) {
            $headers->set('Content-Security-Policy', $admin ? $this->adminPolicy() : $this->sitePolicy((string) $nonce));
        }

        return $response;
    }

    private function sitePolicy(string $nonce): string
    {
        [$scripts, $styles, $connect] = [["'self'", "'nonce-{$nonce}'"], ["'self'", "'unsafe-inline'"], ["'self'"]];

        // فقط توسعه با Vite dev (فایل public/hot): آدرس Vite اغلب IPv6 است ([::1]) که CSP نمی‌پذیرد؛ پس طرح http/ws باز می‌شود.
        // روی سرور فایل hot وجود ندارد و این شاخه هرگز اجرا نمی‌شود
        if (Vite::isRunningHot()) {
            $scripts[] = 'http:';
            $styles[] = 'http:';
            array_push($connect, 'http:', 'ws:');
        }

        return implode('; ', [
            "default-src 'self'",
            'script-src '.implode(' ', $scripts),
            // ویژگی style داخل کامپوننت‌ها (مثل aspect-ratio تصویر) inline است
            'style-src '.implode(' ', $styles),
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            'connect-src '.implode(' ', $connect),
            "frame-src 'self'",
            "media-src 'self'",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }

    private function adminPolicy(): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'unsafe-inline' 'unsafe-eval'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob:",
            "font-src 'self' data:",
            "connect-src 'self'",
            // پیش‌نمایش خبرنامه iframe با srcdoc است
            "frame-src 'self' about:",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}
