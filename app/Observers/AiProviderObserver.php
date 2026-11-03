<?php

namespace App\Observers;

use App\Models\AiProvider;
use Illuminate\Support\Facades\DB;

/**
 * قواعد ذخیره‌ی ارائه‌دهنده:
 * ۱) فقط یک ارائه‌دهنده می‌تواند پیش‌فرض باشد. چرا در observer: هر مسیر ذخیره (فرم پنل، دستور، کد) یک تعریف از «فقط یکی» داشته باشد.
 *    بقیه با update گروهی خاموش می‌شوند؛ این جدول کش سایت ندارد، پس نبود رویداد مدل مشکلی نمی‌سازد.
 * ۲) هر تغییر در لاگ فعالیت ثبت می‌شود، فقط با «نام فیلدهای تغییرکرده». مقدار کلید API هرگز در لاگ نمی‌آید.
 */
class AiProviderObserver
{
    /** نام لاگ فعالیت */
    public const LOG_NAME = 'ai';

    public function saved(AiProvider $provider): void
    {
        $this->logChange($provider);

        if (! $provider->is_default) {
            return;
        }

        DB::transaction(function () use ($provider): void {
            AiProvider::query()
                ->whereKeyNot($provider->getKey())
                ->where('is_default', true)
                ->update(['is_default' => false]);
        });
    }

    public function deleted(AiProvider $provider): void
    {
        activity(self::LOG_NAME)
            ->performedOn($provider)
            ->event('deleted')
            ->withProperties(['name' => $provider->name, 'driver' => $provider->driver])
            ->log('حذف ارائه‌دهنده هوش مصنوعی');
    }

    private function logChange(AiProvider $provider): void
    {
        $changed = array_values(array_diff(array_keys($provider->getChanges()), ['updated_at', 'created_at']));

        if ($changed === [] && ! $provider->wasRecentlyCreated) {
            return;
        }

        activity(self::LOG_NAME)
            ->performedOn($provider)
            ->event($provider->wasRecentlyCreated ? 'created' : 'updated')
            ->withProperties([
                'name' => $provider->name,
                'driver' => $provider->driver,
                'changed_fields' => $changed,
                'api_key_changed' => in_array('api_key', $changed, true),
            ])
            ->log($provider->wasRecentlyCreated ? 'ساخت ارائه‌دهنده هوش مصنوعی' : 'ویرایش ارائه‌دهنده هوش مصنوعی');
    }
}
