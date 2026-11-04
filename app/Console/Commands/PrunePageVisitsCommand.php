<?php

namespace App\Console\Commands;

use App\Models\PageVisit;
use App\Services\SettingService;
use Illuminate\Console\Command;

/**
 * پاک‌سازی روزانه‌ی بازدیدهای خام (page_visits) قدیمی‌تر از مدت نگهداری.
 *
 * چرا امن است: فقط ردیف‌های خام حذف می‌شوند؛ آمار روزانه (visit_daily_stats) و شمارنده‌ی views_count
 * دست نمی‌خورند، پس نمودارها و رتبه‌ها همان می‌مانند. چرا دسته‌ای: حذف یک‌جای میلیون‌ها ردیف جدول را قفل می‌کند.
 */
class PrunePageVisitsCommand extends Command
{
    /** مدت نگهداری پیش‌فرض (روز) اگر تنظیم visit_retention_days معتبر نباشد */
    public const DEFAULT_DAYS = 90;

    /** کمینه و بیشینه‌ی مجاز تنظیم (روز) */
    public const MIN_DAYS = 7;

    public const MAX_DAYS = 730;

    private const CHUNK = 5000;

    protected $signature = 'ava:prune-page-visits
        {--days= : Override the retention period in days (default: the visit_retention_days setting)}';

    protected $description = 'Delete raw page visits older than the retention period (daily stats are kept)';

    public function handle(SettingService $settings): int
    {
        $days = $this->retentionDays($settings);
        $cutoff = now()->subDays($days);
        $deleted = 0;

        do {
            $count = PageVisit::query()->where('visited_at', '<', $cutoff)->limit(self::CHUNK)->delete();
            $deleted += $count;
        } while ($count === self::CHUNK);

        $this->info("Deleted {$deleted} page visits older than {$days} days.");

        return self::SUCCESS;
    }

    /** گزینه‌ی خط فرمان، بعد تنظیمات؛ مقدار نامعتبر یا خارج از بازه به پیش‌فرض برمی‌گردد */
    private function retentionDays(SettingService $settings): int
    {
        $option = $this->option('days');
        $value = is_numeric($option) ? (int) $option : $settings->get('visit_retention_days', self::DEFAULT_DAYS);

        return is_numeric($value) && (int) $value >= self::MIN_DAYS && (int) $value <= self::MAX_DAYS
            ? (int) $value
            : self::DEFAULT_DAYS;
    }
}
