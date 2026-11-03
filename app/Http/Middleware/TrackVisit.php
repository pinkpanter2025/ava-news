<?php

namespace App\Http\Middleware;

use App\Jobs\RecordVisitJob;
use App\Models\User;
use App\Support\BotDetector;
use App\Support\VisitorHash;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * آمارگیر داخلی صفحه‌ی خبر: بعد از ارسال پاسخ، بازدید را در صف می‌گذارد (صفحه کند نمی‌شود).
 * ربات‌ها، کارکنان (کاربر وب با نقش کارمند یا نشست پنل) و درخواست‌های پیش‌بارگذاری شمرده نمی‌شوند.
 */
class TrackVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() === 200 && $this->shouldCount($request)) {
            $now = now();
            $path = $request->getPathInfo();
            $newsId = (int) $request->route('id');
            $referrer = $this->referrerHost($request);
            $hash = VisitorHash::make((string) $request->ip(), (string) $request->userAgent(), $now);

            RecordVisitJob::dispatch($newsId, $hash, $path, $referrer, $now->toDateTimeString())->afterResponse();
        }

        return $response;
    }

    private function shouldCount(Request $request): bool
    {
        if (! $request->isMethod('GET') || BotDetector::isBot($request->userAgent())) {
            return false;
        }

        // مرورگر هنگام پیش‌بارگذاری لینک هم درخواست می‌فرستد؛ بازدید واقعی نیست
        $purpose = strtolower((string) ($request->header('Sec-Purpose') ?? $request->header('Purpose') ?? ''));
        if (str_contains($purpose, 'prefetch') || str_contains($purpose, 'prerender')) {
            return false;
        }

        return ! $this->isStaff($request);
    }

    private function isStaff(Request $request): bool
    {
        $user = $request->user();

        if ($user instanceof User && $user->hasAnyRole(['reporter', 'editor', 'chief_editor', 'super_admin'])) {
            return true;
        }

        // ورود پنل مدیریت (گارد جدا) هم کارمند حساب می‌شود
        return Auth::guard('admin')->check();
    }

    /** فقط نام میزبان مرجع ذخیره می‌شود (نه مسیر و پارامتر)، و مرجع داخلی سایت حذف می‌شود */
    private function referrerHost(Request $request): ?string
    {
        $host = parse_url((string) $request->headers->get('referer'), PHP_URL_HOST);

        if (! is_string($host) || $host === '' || $host === $request->getHost()) {
            return null;
        }

        return mb_substr($host, 0, 190);
    }
}
