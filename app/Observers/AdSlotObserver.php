<?php

namespace App\Observers;

use App\Models\AdSlot;
use App\Services\Cache\SiteCache;

/**
 * کش تبلیغات و لاگ تغییر کد تبلیغ.
 *
 * چرا لاگ در observer: کد تبلیغ در سایت عمومی اجرا می‌شود (ریسک XSS/ردیابی)، پس هر تغییرش از هر مسیر
 * (فرم پنل، کنسول، seeder) باید ثبت شود. متن کامل کد در لاگ نمی‌آید (حجیم است و ممکن است توکن شبکه تبلیغاتی داشته باشد)؛
 * هش SHA-256 قدیم و جدید و طول آن‌ها برای ردیابی «چه کسی، کی و چقدر عوض کرد» کافی است.
 */
class AdSlotObserver
{
    /** نام لاگ فعالیت‌های تبلیغات */
    public const LOG_NAME = 'ads';

    public function __construct(private readonly SiteCache $cache) {}

    public function saved(AdSlot $slot): void
    {
        $this->cache->forgetAds();

        if ($slot->wasChanged('code')) {
            $this->logCodeChange($slot);
        }
    }

    public function deleted(AdSlot $slot): void
    {
        $this->cache->forgetAds();
    }

    private function logCodeChange(AdSlot $slot): void
    {
        $old = $this->normalize($slot->getOriginal('code'));
        $new = $this->normalize($slot->code);
        $actor = auth()->guard((string) config('admin.guard'))->user();

        activity(self::LOG_NAME)
            ->performedOn($slot)
            ->causedBy($actor)
            ->event('code_changed')
            ->withProperties([
                'slot_key' => $slot->key,
                'user_id' => $actor?->getAuthIdentifier(),
                'old_sha256' => $old === null ? null : hash('sha256', $old),
                'new_sha256' => $new === null ? null : hash('sha256', $new),
                'old_length' => $old === null ? 0 : mb_strlen($old),
                'new_length' => $new === null ? 0 : mb_strlen($new),
            ])
            ->log('تغییر کد تبلیغ جایگاه «'.$slot->key.'»');
    }

    /** مقدار خالی و null یکسان حساب می‌شوند */
    private function normalize(mixed $code): ?string
    {
        return is_string($code) && $code !== '' ? $code : null;
    }
}
