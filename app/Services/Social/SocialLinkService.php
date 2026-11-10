<?php

namespace App\Services\Social;

use App\Models\SocialLink;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Media\BrandingStorage;
use App\Support\SocialIcons;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * شبکه‌های اجتماعی پویا سایت: ذخیره‌ی فهرست از تنظیمات سایت و خروجی عمومی (Inertia).
 * ذخیره همیشه از مسیر مدل است تا کش فهرست عمومی پاک شود؛ اعتبارسنجی سمت سرور مستقل از فرم است.
 */
class SocialLinkService
{
    public const CACHE_KEY = 'ava:social-links';

    /** سقف تعداد شبکه‌ها؛ جلوی فهرست بی‌پایان در فوتر را می‌گیرد */
    public const MAX_LINKS = 20;

    public const MAX_NAME_LENGTH = 60;

    public function __construct(private readonly BrandingStorage $branding) {}

    public static function flush(): void
    {
        Cache::forget(self::CACHE_KEY);
    }

    /**
     * فهرست عمومی (فقط فعال‌ها، به ترتیب). آدرس آیکون سفارشی عمومی است، نه مسیر دیسک.
     * url = null یعنی هنوز لینکی وارد نشده: فوتر آیکون را کم‌رنگ و غیرقابل کلیک نشان می‌دهد.
     *
     * @return list<array{name: string, url: string|null, icon: string, icon_url: string|null}>
     */
    public function publicList(): array
    {
        /** @var list<array{name: string, url: string|null, icon: string, icon_url: string|null}> */
        return Cache::rememberForever(self::CACHE_KEY, fn (): array => SocialLink::query()
            ->where('is_active', true)
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            // سطر قدیمی یا دستکاری‌شده با آدرس نامعتبر هرگز به سایت نمی‌رسد؛ آدرس خالی مجاز است (آیکون بدون لینک)
            ->filter(fn (SocialLink $link): bool => self::isBlank($link->url) || self::urlError((string) $link->url) === null)
            ->map(fn (SocialLink $link): array => [
                'name' => $link->name,
                'url' => self::isBlank($link->url) ? null : trim((string) $link->url),
                'icon' => $link->icon,
                'icon_url' => $link->icon === SocialIcons::CUSTOM && $link->custom_icon !== null ? $this->branding->url($link->custom_icon) : null,
            ])->values()->all());
    }

    /**
     * ردیف‌های فرم تنظیمات (همه، فعال و غیرفعال).
     *
     * @return list<array{id: int, name: string, url: string, icon: string, custom_icon: string, is_active: bool}>
     */
    public function forForm(): array
    {
        $rows = [];

        foreach (SocialLink::query()->orderBy('sort_order')->orderBy('id')->get() as $link) {
            $rows[] = [
                'id' => $link->id,
                'name' => $link->name,
                'url' => (string) $link->url,
                'icon' => $link->icon,
                'custom_icon' => (string) $link->custom_icon,
                'is_active' => $link->is_active,
            ];
        }

        return $rows;
    }

    public static function isBlank(?string $url): bool
    {
        return trim((string) $url) === '';
    }

    /** پیام خطای آدرس شبکه اجتماعی، یا null اگر معتبر است: فقط https، بدون نام کاربری/رمز، با دامنه‌ی واقعی */
    public static function urlError(string $url): ?string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';

        if ($url === '' || strlen($url) > 255 || ! is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return 'آدرس باید با https شروع شود.';
        }

        if (isset($parts['user']) || isset($parts['pass']) || ! str_contains($host, '.') || filter_var($host, FILTER_VALIDATE_IP) !== false
            || preg_match('/^[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) !== 1) {
            return 'آدرس معتبر نیست.';
        }

        return null;
    }

    /**
     * فهرست را با ردیف‌های فرم همگام می‌کند: ردیف دارای id ویرایش می‌شود، بدون id ساخته می‌شود،
     * و ردیفی که دیگر در فرم نیست حذف می‌شود (فایل SVG آن در storage می‌ماند). ترتیب فرم، ترتیب نمایش است.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{created: int, updated: int, deleted: int}
     *
     * @throws AdminActionException
     */
    public function sync(array $rows, ?User $actor = null): array
    {
        if (count($rows) > self::MAX_LINKS) {
            throw new AdminActionException('حداکثر '.self::MAX_LINKS.' شبکه اجتماعی مجاز است.');
        }

        $clean = array_map(fn (array $row): array => $this->validated($row), $rows);

        $result = DB::transaction(function () use ($clean): array {
            $existing = SocialLink::query()->get()->keyBy('id');
            $kept = [];
            $result = ['created' => 0, 'updated' => 0, 'deleted' => 0];

            foreach ($clean as $index => $values) {
                $values['sort_order'] = $index + 1;
                $link = $values['id'] !== null ? $existing->get($values['id']) : null;
                unset($values['id']);

                if ($link === null) {
                    SocialLink::query()->create($values);
                    $result['created']++;

                    continue;
                }

                $kept[] = $link->id;
                $link->fill($values);

                if ($link->isDirty()) {
                    $link->save();
                    $result['updated']++;
                }
            }

            foreach ($existing as $id => $link) {
                if (! in_array($id, $kept, true)) {
                    $link->delete();
                    $result['deleted']++;
                }
            }

            return $result;
        });

        if (array_sum($result) > 0) {
            // فقط شمار تغییرها در لاگ؛ آدرس‌ها و نام‌ها نمی‌آیند
            activity('settings')->causedBy($actor)->event('social_links_updated')->withProperties($result)->log('ذخیره شبکه‌های اجتماعی');
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array{id: int|null, name: string, url: string|null, icon: string, custom_icon: string|null, is_active: bool}
     *
     * @throws AdminActionException
     */
    private function validated(array $row): array
    {
        $name = trim((string) ($row['name'] ?? ''));
        $url = trim((string) ($row['url'] ?? ''));
        $icon = (string) ($row['icon'] ?? '');
        $customIcon = trim((string) ($row['custom_icon'] ?? ''));

        if ($name === '' || mb_strlen($name) > self::MAX_NAME_LENGTH) {
            throw new AdminActionException('نام شبکه اجتماعی لازم است (حداکثر '.self::MAX_NAME_LENGTH.' نویسه).');
        }

        // آدرس اختیاری است؛ ولی اگر وارد شد باید معتبر باشد
        if ($url !== '' && ($error = self::urlError($url)) !== null) {
            throw new AdminActionException("«{$name}»: {$error}");
        }

        if (! array_key_exists($icon, SocialIcons::options())) {
            throw new AdminActionException("«{$name}»: آیکون معتبر نیست.");
        }

        if ($icon === SocialIcons::CUSTOM && ! $this->branding->isSvgPath($customIcon)) {
            throw new AdminActionException("«{$name}»: فایل SVG آیکون معتبر نیست.");
        }

        return [
            'id' => isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null,
            'name' => $name,
            'url' => $url === '' ? null : $url,
            'icon' => $icon,
            'custom_icon' => $icon === SocialIcons::CUSTOM ? $customIcon : null,
            'is_active' => (bool) ($row['is_active'] ?? false),
        ];
    }
}
