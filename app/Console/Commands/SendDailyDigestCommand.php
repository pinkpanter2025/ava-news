<?php

namespace App\Console\Commands;

use App\Services\FeatureService;
use App\Services\Newsletter\DailyDigest;
use Illuminate\Console\Command;

/**
 * هر ساعت از scheduler اجرا می‌شود؛ فقط در ساعت تنظیم‌شده (و فقط یک‌بار در روز) خلاصه‌ی روزانه را می‌فرستد.
 * با خاموش بودن ویژگی «خلاصه‌ی روزانه‌ی خبرنامه» یا EMAIL_ENABLED=false هیچ ایمیلی نمی‌رود.
 */
class SendDailyDigestCommand extends Command
{
    protected $signature = 'ava:send-daily-digest
        {--force : Ignore the configured hour and the already-sent mark}';

    protected $description = 'Queue the daily news digest newsletter at the configured hour';

    public function handle(FeatureService $features, DailyDigest $digest): int
    {
        if (! $features->isEnabled('daily_digest')) {
            $this->info('The daily digest is disabled.');

            return self::SUCCESS;
        }

        $now = now();

        if (! $this->option('force') && ($now->hour !== $digest->hour() || $digest->alreadySent($now))) {
            return self::SUCCESS;
        }

        $queued = $digest->send($now);
        $this->info("Daily digest: {$queued} emails queued.");

        return self::SUCCESS;
    }
}
