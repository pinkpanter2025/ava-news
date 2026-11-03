<?php

namespace App\Http\Middleware;

use App\Models\Redirect;
use App\Services\Redirects\NotFoundLogger;
use App\Services\Redirects\RedirectResolver;
use App\Support\RedirectPath;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function Illuminate\Support\defer;

/**
 * اعمال ریدایرکت‌های ثبت‌شده و ثبت آدرس‌های ۴۰۴ (فقط GET و HEAD).
 *
 * چرا middleware سراسری: آدرس ۴۰۴ هیچ route ای ندارد و middleware گروه web برایش اجرا نمی‌شود.
 * ریدایرکت قبل از مسیریابی بررسی می‌شود (نقشه‌ی کش‌شده، بدون کوئری)؛ نوشتن شمارنده‌ها بعد از ارسال پاسخ (defer) است
 * تا سرعت پاسخ و دسترس‌پذیری سایت به دیتابیس لاگ وابسته نشود، و هر خطای آن هرگز پاسخ را خراب نمی‌کند.
 */
class HandleRedirectsAndNotFound
{
    public function __construct(
        private readonly RedirectResolver $resolver,
        private readonly NotFoundLogger $logger,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethod('GET') && ! $request->isMethod('HEAD')) {
            return $next($request);
        }

        $path = RedirectPath::normalize($request->getPathInfo());
        $trackable = RedirectPath::isStorable($path) && ! RedirectPath::isReserved($path);

        if ($trackable && ($redirect = $this->safeFind($path)) !== null) {
            defer(fn () => Redirect::query()->whereKey($redirect['id'])->increment('hits'));

            return new RedirectResponse($this->location($request, $redirect['to']), $redirect['status']);
        }

        $response = $next($request);

        if ($trackable && $response->getStatusCode() === 404 && ! $request->expectsJson()) {
            defer(fn () => $this->logger->record($path));
        }

        return $response;
    }

    /**
     * خرابی دیتابیس/کش هنگام جستجوی ریدایرکت نباید کل سایت را از کار بیندازد.
     *
     * @return array{id: int, to: string, status: int}|null
     */
    private function safeFind(string $path): ?array
    {
        try {
            return $this->resolver->find($path);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * آدرس کامل مقصد. مسیر داخلی درصدی‌کدگذاری می‌شود (نامک فارسی در هدر Location باید ASCII باشد)
     * و query درخواست اصلی (مثل utm) حفظ می‌شود مگر مقصد خودش query داشته باشد.
     */
    private function location(Request $request, string $to): string
    {
        if (! str_starts_with($to, '/')) {
            return $to;
        }

        $query = '';
        if (str_contains($to, '?')) {
            [$to, $targetQuery] = explode('?', $to, 2);
            $query = '?'.$targetQuery;
        } elseif (($original = $request->getQueryString()) !== null && $original !== '') {
            $query = '?'.$original;
        }

        return $request->getSchemeAndHttpHost().RedirectPath::encode($to).$query;
    }
}
