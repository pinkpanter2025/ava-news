<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Services\Dashboard\DashboardStats;
use App\Support\Admin\DashboardLinks;
use App\Support\PersianFormat;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

/** کارت‌های آمار روز: بازدید، انتشار، منتظر تأیید و (فقط سردبیر/مدیر) هزینه هوش مصنوعی */
class DashboardStatsOverview extends StatsOverviewWidget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 1;

    /** رندر مستقیم در HTML صفحه (بدون بارگذاری تنبل) */
    protected static bool $isLazy = false;

    /** آمار ۵ دقیقه کش می‌شود؛ پیمایش مکرر فایده‌ای ندارد */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    /** @return array<Stat> */
    protected function getStats(): array
    {
        $audience = static::audience();
        $stats = app(DashboardStats::class);
        $overview = $stats->overview($audience);
        $suffix = $audience->isAuthorScoped ? ' (خبرهای شما)' : '';

        $cards = [
            Stat::make('بازدید امروز'.$suffix, PersianFormat::number($overview['visits_today']))
                ->description($overview['visits_today'] === 0 ? 'داده‌ای ثبت نشده' : 'مجموع بازدید امروز')
                ->icon('heroicon-o-eye'),
            Stat::make('خبر منتشرشده امروز'.$suffix, PersianFormat::number($overview['published_today']))
                ->icon('heroicon-o-newspaper'),
            Stat::make('خبرهای منتظر تأیید'.$suffix, PersianFormat::number($overview['pending_news']))
                ->icon('heroicon-o-clock')
                ->color($overview['pending_news'] > 0 ? 'warning' : 'gray')
                // لینک فقط وقتی وصل می‌شود که فهرست اخبار ساخته شده باشد (DashboardLinks)
                ->url(DashboardLinks::pendingNews()),
        ];

        // کارت هزینه برای نقش‌های دیگر ساخته نمی‌شود تا اصلاً در HTML نیاید
        if ($audience->canSeeConfidential) {
            $cards[] = $this->aiCostStat($stats);
        }

        return $cards;
    }

    private function aiCostStat(DashboardStats $stats): Stat
    {
        $cost = $stats->aiCost();
        $budget = PersianFormat::number($cost['budget'], 2).' دلار';

        return Stat::make('هزینه هوش مصنوعی امروز', PersianFormat::number($cost['spent'], 4).' دلار')
            ->description($cost['is_over_budget'] ? 'هشدار: از سقف روزانه گذشته است (سقف '.$budget.')' : 'سقف روزانه '.$budget)
            ->icon($cost['is_over_budget'] ? 'heroicon-o-exclamation-triangle' : 'heroicon-o-cpu-chip')
            ->color($cost['is_over_budget'] ? 'danger' : 'success');
    }
}
