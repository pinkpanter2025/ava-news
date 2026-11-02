<?php

namespace App\Services\Ads;

use App\Enums\AdSlotType;
use App\Models\AdSlot;
use App\Models\Media;
use App\Models\User;
use App\Policies\AdSlotPolicy;
use App\Services\AdminActionException;
use App\Services\Media\ImageProcessor;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ویرایش جایگاه‌های تبلیغاتی (ساخت و حذف جایگاه وجود ندارد؛ پنج جایگاه ثابت از seeder می‌آید).
 *
 * چرا سرویس مرکزی: فرم پنل کد تبلیغ را برای دبیر پنهان می‌کند، ولی درخواست Livewire قابل دستکاری است؛
 * قانون «تبلیغ کدی فقط مدیر کل» باید سمت سرور اجبار شود. تغییر کد در AdSlotObserver لاگ می‌شود (هش، نه متن کامل).
 */
class AdSlotService
{
    /** سقف طول کد تبلیغ (نویسه) */
    public const MAX_CODE_LENGTH = 20000;

    /** سقف طول لینک تبلیغ */
    private const MAX_URL_LENGTH = 2048;

    /** بیشترین انحراف مجاز نسبت عرض به ارتفاع تصویر از نسبت جایگاه (۵ درصد) */
    public const RATIO_TOLERANCE = 0.05;

    /**
     * @param  array<string, mixed>  $data  type، image، code، url، starts_at، ends_at، is_active
     *
     * @throws AdminActionException
     */
    public function update(AdSlot $slot, array $data, User $actor): AdSlot
    {
        if (! Gate::forUser($actor)->allows('update', $slot)) {
            throw new AdminActionException($slot->holdsCode()
                ? 'فقط مدیر کل می‌تواند جایگاه کدی را ویرایش کند.'
                : 'شما اجازه ویرایش تبلیغات را ندارید.');
        }

        $type = $this->resolveType($slot, $data, $actor);
        $image = $this->resolveImage($slot, $data);
        $url = $this->resolveUrl($data['url'] ?? null);
        [$startsAt, $endsAt] = $this->resolveDates($data);
        $isActive = (bool) ($data['is_active'] ?? false);

        $code = $slot->code;
        if ($type === AdSlotType::Code) {
            $code = $this->resolveCode($data, $slot);
        } elseif ($slot->code !== null) {
            // مدیر کل جایگاه کدی را به تصویر برمی‌گرداند: کد خاموش‌شده نباید بی‌دلیل در دیتابیس بماند (تغییر لاگ می‌شود)
            $code = null;
        }

        if ($isActive && ($type === AdSlotType::Image ? $image === null : ($code === null || $code === ''))) {
            throw new AdminActionException($type === AdSlotType::Image
                ? 'برای فعال کردن تبلیغ تصویری، تصویر را آپلود کنید.'
                : 'برای فعال کردن تبلیغ کدی، کد را وارد کنید.');
        }

        return DB::transaction(function () use ($slot, $type, $image, $code, $url, $startsAt, $endsAt, $isActive): AdSlot {
            $slot->type = $type;
            $slot->image = $image;
            $slot->code = $code;
            $slot->url = $url;
            $slot->starts_at = $startsAt;
            $slot->ends_at = $endsAt;
            $slot->is_active = $isActive;
            $slot->save();

            return $slot;
        });
    }

    /**
     * بررسی نسبت ابعاد تصویر نسبت به اندازه‌ی جایگاه (مثلاً 970x90).
     * چرا نسبت و نه اندازه‌ی دقیق: ImageProcessor تصویر را به WebP و چند اندازه تبدیل می‌کند و فقط کوچک‌کردن انجام می‌دهد؛
     * ولی نسبت باید با جایگاه بخواند، وگرنه تبلیغ در سایت کشیده یا بریده نمایش داده می‌شود.
     *
     * @throws AdminActionException
     */
    public function assertRatioMatches(AdSlot $slot, int $width, int $height): void
    {
        $target = self::targetRatio($slot);

        if ($target === null || $width < 1 || $height < 1) {
            return;
        }

        $actual = $width / $height;

        if (abs($actual - $target) / $target > self::RATIO_TOLERANCE) {
            throw new AdminActionException('نسبت ابعاد تصویر با جایگاه نمی‌خواند. اندازه‌ی توصیه‌شده: '.self::recommendedSize($slot).' پیکسل (یا دو برابر آن برای صفحه‌های با وضوح بالا).');
        }
    }

    /** اندازه‌ی توصیه‌شده‌ی جایگاه، مثل «970×90» (برای متن راهنمای فرم) */
    public static function recommendedSize(AdSlot $slot): string
    {
        return str_replace('x', '×', (string) $slot->size);
    }

    /** نسبت عرض به ارتفاع جایگاه از ستون size («970x90»)، یا null اگر اندازه ثبت نشده */
    private static function targetRatio(AdSlot $slot): ?float
    {
        if (preg_match('/^(\d+)x(\d+)$/', (string) $slot->size, $matches) !== 1 || (int) $matches[2] === 0) {
            return null;
        }

        return (int) $matches[1] / (int) $matches[2];
    }

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    private function resolveType(AdSlot $slot, array $data, User $actor): AdSlotType
    {
        $type = isset($data['type']) && is_string($data['type']) ? AdSlotType::tryFrom($data['type']) : $slot->type;

        if ($type === null) {
            throw new AdminActionException('نوع تبلیغ نامعتبر است.');
        }

        // دبیر هرگز نوع «کد» را نمی‌گذارد و کدی هم نمی‌فرستد (درخواست دستکاری‌شده رد می‌شود)
        if (! AdSlotPolicy::canManageCode($actor)) {
            $sendsCode = $type === AdSlotType::Code || (isset($data['code']) && is_string($data['code']) && trim($data['code']) !== '');

            if ($sendsCode) {
                throw new AdminActionException('فقط مدیر کل می‌تواند تبلیغ کدی تنظیم کند.');
            }
        }

        return $type;
    }

    /**
     * مسیر تصویر باید مسیر یک تصویر پردازش‌شده‌ی خودمان (Media) باشد و نسبتش با جایگاه بخواند.
     * مسیر ثابت‌مانده‌ی قبلی دوباره سنجیده نمی‌شود.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    private function resolveImage(AdSlot $slot, array $data): ?string
    {
        if (! array_key_exists('image', $data)) {
            return $slot->image;
        }

        $path = is_array($data['image']) ? (reset($data['image']) ?: null) : $data['image'];
        $path = is_string($path) && $path !== '' ? $path : null;

        if ($path === null || $path === $slot->image) {
            return $path;
        }

        $media = Media::query()->where('disk', ImageProcessor::DISK)->where('path', $path)->first(['id', 'width', 'height']);
        if ($media === null) {
            throw new AdminActionException('تصویر انتخاب‌شده معتبر نیست؛ دوباره آپلود کنید.');
        }

        $this->assertRatioMatches($slot, (int) $media->width, (int) $media->height);

        return $path;
    }

    /**
     * کد تبلیغ؛ فقط مدیر کل به اینجا می‌رسد. کد ارسال‌نشده یعنی بدون تغییر.
     *
     * @param  array<string, mixed>  $data
     *
     * @throws AdminActionException
     */
    private function resolveCode(array $data, AdSlot $slot): ?string
    {
        if (! array_key_exists('code', $data)) {
            return $slot->code;
        }

        $code = is_string($data['code']) ? trim($data['code']) : '';

        if (mb_strlen($code) > self::MAX_CODE_LENGTH) {
            throw new AdminActionException('کد تبلیغ حداکثر '.self::MAX_CODE_LENGTH.' نویسه می‌تواند باشد.');
        }

        return $code === '' ? null : $code;
    }

    /**
     * لینک تبلیغ: فقط http یا https (بدون javascript:، data: و مسیر نسبی).
     *
     * @throws AdminActionException
     */
    private function resolveUrl(mixed $value): ?string
    {
        $url = is_string($value) ? trim($value) : '';

        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';

        if (strlen($url) > self::MAX_URL_LENGTH
            || preg_match('/[\x00-\x20\x7F]/', $url) === 1
            || ! is_array($parts)
            || ! in_array($scheme, ['http', 'https'], true)
            || ($parts['host'] ?? '') === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            throw new AdminActionException('لینک تبلیغ معتبر نیست؛ فقط آدرس کامل http یا https مجاز است.');
        }

        return $url;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: ?CarbonInterface, 1: ?CarbonInterface}
     *
     * @throws AdminActionException
     */
    private function resolveDates(array $data): array
    {
        $startsAt = $this->parseDate($data['starts_at'] ?? null);
        $endsAt = $this->parseDate($data['ends_at'] ?? null);

        if ($startsAt !== null && $endsAt !== null && ! $endsAt->greaterThan($startsAt)) {
            throw new AdminActionException('تاریخ پایان باید بعد از تاریخ شروع باشد.');
        }

        return [$startsAt, $endsAt];
    }

    private function parseDate(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
    }
}
