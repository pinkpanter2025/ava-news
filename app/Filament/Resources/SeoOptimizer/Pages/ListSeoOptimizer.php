<?php

namespace App\Filament\Resources\SeoOptimizer\Pages;

use App\Filament\Resources\SeoOptimizer\SeoOptimizerResource;
use App\Jobs\RecalculateSeoScoresJob;
use App\Models\User;
use App\Services\Seo\NewsSeoScorer;
use App\Support\PersianFormat;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;

/** فهرست بهینه‌ساز سئو + دکمه‌ی محاسبه‌ی دوباره‌ی امتیاز همه‌ی خبرها (در صف) */
class ListSeoOptimizer extends ListRecords
{
    protected static string $resource = SeoOptimizerResource::class;

    /** وضعیت آخرین محاسبه‌ی گروهی زیر عنوان صفحه */
    public function getSubheading(): string|Htmlable|null
    {
        $run = app(NewsSeoScorer::class)->lastRun();

        if ($run === null) {
            return 'هنوز محاسبه‌ی گروهی انجام نشده است.';
        }

        $started = isset($run['started_at']) && is_string($run['started_at']) ? PersianFormat::dateTime(CarbonImmutable::parse($run['started_at'])) : '—';
        $count = PersianFormat::number((int) ($run['processed'] ?? 0));

        return ($run['status'] ?? null) === 'running'
            ? "محاسبه در حال انجام است ({$count} خبر تا الان؛ شروع: {$started})."
            : "آخرین محاسبه‌ی گروهی: {$started} — {$count} خبر.";
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('recalculate')
                ->label('محاسبه دوباره امتیاز همه خبرها')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color('primary')
                ->requiresConfirmation()
                ->modalHeading('محاسبه دوباره امتیاز سئو؟')
                ->modalDescription('امتیاز همه‌ی خبرها در صف دوباره حساب می‌شود. برای اجرا باید queue worker روشن باشد.')
                ->visible(fn (): bool => self::userCan('seo.recalculate'))
                ->action(function (): void {
                    abort_unless(self::userCan('seo.recalculate'), 403);

                    app(NewsSeoScorer::class)->markRun(['status' => 'running', 'processed' => 0, 'started_at' => now()->toIso8601String()]);
                    RecalculateSeoScoresJob::dispatch(0, 0, now()->toIso8601String());

                    Notification::make()->success()->title('محاسبه در صف قرار گرفت')->body('نتیجه را بعد از چند لحظه در همین صفحه ببینید.')->send();
                }),
        ];
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability);
    }
}
