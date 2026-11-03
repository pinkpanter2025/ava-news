<?php

namespace App\Services\Redirects;

use App\Models\Redirect;
use App\Services\Cache\SiteCache;

/**
 * پیدا کردن ریدایرکت یک مسیر برای middleware.
 *
 * چرا یک نقشه‌ی کش‌شده: middleware روی هر درخواست سایت اجرا می‌شود؛ یک کوئری برای هر بازدید قابل قبول نیست.
 * تا سقف MAX_CACHED ریدایرکت کل نقشه یک‌بار کش می‌شود (کلید نسخه‌دار SiteCache، با هر تغییر ریدایرکت پاک می‌شود)؛
 * بیشتر از آن کش نمی‌شود و جستجو با ایندکس یکتای from_path انجام می‌شود (کش پر از مسیرهای ۴۰۴ نمی‌شود).
 */
class RedirectResolver
{
    /** حداکثر تعداد ریدایرکتی که کل نقشه‌شان کش می‌شود */
    public const MAX_CACHED = 5000;

    /** ماندگاری کش نقشه (ثانیه)؛ با تغییر ریدایرکت زودتر پاک می‌شود */
    private const TTL = 3600;

    public function __construct(private readonly SiteCache $cache) {}

    /**
     * @return array{id: int, to: string, status: int}|null
     */
    public function find(string $path): ?array
    {
        $map = $this->map();

        if ($map !== null) {
            return $map[$path] ?? null;
        }

        $redirect = Redirect::query()->where('from_path', $path)->first(['id', 'to_path', 'status_code']);

        return $redirect === null ? null : ['id' => (int) $redirect->getKey(), 'to' => $redirect->to_path, 'status' => (int) $redirect->status_code];
    }

    /**
     * کل نقشه‌ی مسیر ← مقصد، یا null اگر ریدایرکت‌ها از سقف بیشتر باشند.
     *
     * @return array<string, array{id: int, to: string, status: int}>|null
     */
    private function map(): ?array
    {
        /** @var array<string, array{id: int, to: string, status: int}>|false $map */
        $map = $this->cache->remember(SiteCache::GROUP_REDIRECTS, 'map', self::TTL, function (): array|false {
            if (Redirect::query()->count() > self::MAX_CACHED) {
                return false;
            }

            $map = [];
            foreach (Redirect::query()->get(['id', 'from_path', 'to_path', 'status_code']) as $redirect) {
                $map[$redirect->from_path] = ['id' => (int) $redirect->getKey(), 'to' => $redirect->to_path, 'status' => (int) $redirect->status_code];
            }

            return $map;
        });

        return $map === false ? null : $map;
    }
}
