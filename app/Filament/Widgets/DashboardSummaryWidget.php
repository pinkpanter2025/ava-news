<?php

namespace App\Filament\Widgets;

use App\Filament\Concerns\ResolvesDashboardAudience;
use App\Filament\Resources\Comments\CommentResource;
use App\Services\Dashboard\DashboardInsights;
use App\Support\Admin\DashboardLinks;
use App\Support\Admin\Sparkline;
use App\Support\PersianFormat;
use Filament\Widgets\Widget;

/**
 * کارت‌های خلاصه‌ی بالای داشبورد: بازدید امروز (با درصد تغییر نسبت به دیروز)، خبر منتشرشده امروز،
 * منتظر تأیید و نظرهای منتظر؛ هر کارت روند ۷ روزه و رنگ وضعیت دارد. خبرنگار فقط آمار خبرهای خودش را می‌بیند.
 */
class DashboardSummaryWidget extends Widget
{
    use ResolvesDashboardAudience;

    protected static ?int $sort = 1;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    /** @var view-string */
    protected string $view = 'filament.widgets.dashboard-summary';

    public static function canView(): bool
    {
        return static::audience()->userId !== null;
    }

    /** @return array<string, mixed> */
    protected function getViewData(): array
    {
        $audience = static::audience();
        $icons = ['visits' => 'heroicon-o-eye', 'published' => 'heroicon-o-newspaper', 'pending_news' => 'heroicon-o-clock', 'pending_comments' => 'heroicon-o-chat-bubble-left-right'];
        $cards = [];

        foreach (app(DashboardInsights::class)->summary($audience) as $card) {
            $change = $card['change'];

            $cards[] = $card + [
                'icon' => $icons[$card['key']] ?? 'heroicon-o-chart-bar',
                'display' => PersianFormat::number($card['value']),
                'points' => Sparkline::points($card['series']),
                'change_label' => $change === null ? null : ($change >= 0 ? '▲ ' : '▼ ').PersianFormat::number(abs($change), 1).'٪ نسبت به دیروز',
                'suffix' => $audience->isAuthorScoped ? ' (خبرهای شما)' : '',
                'url' => match ($card['key']) {
                    'pending_news' => DashboardLinks::pendingNews(),
                    'pending_comments' => CommentResource::canAccess() ? CommentResource::getUrl('index', ['filters' => ['status' => ['value' => 'pending']]]) : null,
                    default => null,
                },
            ];
        }

        return ['cards' => $cards];
    }
}
