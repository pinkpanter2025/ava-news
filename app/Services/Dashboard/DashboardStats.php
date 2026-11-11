<?php

namespace App\Services\Dashboard;

use App\Enums\AiJobStatus;
use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Enums\ServiceHealth;
use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Models\Comment;
use App\Models\News;
use App\Models\PriceSource;
use App\Models\RssFeed;
use App\Models\VisitDailyStat;
use App\Services\Ai\AiReadiness;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\Backup\BackupSchedule;
use App\Services\Backup\SiteBackupBuilder;
use App\Support\PersianFormat;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * آمار داشبورد پنل با کش کوتاه‌مدت.
 * چرا یک سرویس مرکزی: ویجت‌ها فقط نمایش می‌دهند، کوئری و کش یک جا می‌ماند و جدا از Filament تست می‌شود.
 * همه روزها به وقت app timezone (Asia/Tehran) حساب می‌شوند، نه UTC.
 *
 * @phpstan-type ServiceItem array{key: string, label: string, health: ServiceHealth, summary: string, details: list<string>, meter: int|null}
 */
class DashboardStats
{
    /** عمر کش نتیجه کوئری‌ها (ثانیه) */
    public const CACHE_TTL = 300;

    /** تعداد روزهای نمودار بازدید (شامل امروز) */
    public const CHART_DAYS = 7;

    /** تعداد ردیف جدول‌های کوتاه */
    public const TABLE_ROWS = 5;

    /** سقف روزانه پیش‌فرض هزینه هوش مصنوعی (دلار) اگر تنظیم نشده باشد */
    private const DEFAULT_AI_BUDGET = 1.0;

    /** حداکثر طول خلاصه خطا در کارت وضعیت */
    private const ERROR_SUMMARY_LENGTH = 120;

    /** حداکثر تعداد خطاهایی که نام‌شان فهرست می‌شود */
    private const MAX_LISTED_ERRORS = 5;

    /**
     * کارت‌های آمار عمومی
     *
     * @return array{visits_today: int, published_today: int, pending_news: int}
     */
    public function overview(DashboardAudience $audience): array
    {
        return $this->remember('overview', $audience->cacheScope(), function () use ($audience): array {
            $todayStart = CarbonImmutable::now()->startOfDay();

            $news = fn (): Builder => News::query()
                ->when($audience->authorId() !== null, fn (Builder $query) => $query->where('author_id', $audience->authorId()));

            return [
                'visits_today' => (int) $this->visitsQuery($audience)->where('date', $todayStart->toDateString())->sum('views'),
                'published_today' => $news()
                    ->where('status', NewsStatus::Published)
                    ->whereBetween('published_at', [$todayStart, $todayStart->endOfDay()])
                    ->count(),
                'pending_news' => $news()->where('status', NewsStatus::Pending)->count(),
            ];
        });
    }

    /**
     * هزینه هوش مصنوعی امروز نسبت به سقف روزانه (دلار)
     *
     * @return array{spent: float, budget: float, is_over_budget: bool}
     */
    public function aiCost(): array
    {
        return $this->remember('ai-cost', 'all', function (): array {
            $todayStart = CarbonImmutable::now()->startOfDay();
            $spent = (float) AiJob::query()
                ->whereBetween('created_at', [$todayStart, $todayStart->endOfDay()])
                ->sum('cost');

            $configured = setting('ai_daily_budget_usd', self::DEFAULT_AI_BUDGET);
            $budget = is_numeric($configured) ? (float) $configured : self::DEFAULT_AI_BUDGET;

            return ['spent' => $spent, 'budget' => $budget, 'is_over_budget' => $budget > 0 && $spent >= $budget];
        });
    }

    /**
     * بازدید روزانه ۷ روز اخیر؛ روز بدون داده صفر است.
     *
     * @return array{labels: list<string>, data: list<int>}
     */
    public function visitsChart(DashboardAudience $audience): array
    {
        return $this->remember('visits-chart', $audience->cacheScope(), function () use ($audience): array {
            $firstDay = CarbonImmutable::now()->startOfDay()->subDays(self::CHART_DAYS - 1);

            /** @var array<string, int|string> $totals */
            $totals = $this->visitsQuery($audience)
                ->toBase()
                ->where('date', '>=', $firstDay->toDateString())
                ->groupBy('date')
                ->selectRaw('date, SUM(views) as total')
                ->pluck('total', 'date')
                ->all();

            $labels = [];
            $data = [];
            for ($offset = 0; $offset < self::CHART_DAYS; $offset++) {
                $day = $firstDay->addDays($offset);
                $labels[] = PersianFormat::weekdayLabel($day);
                $data[] = (int) ($totals[$day->toDateString()] ?? 0);
            }

            return ['labels' => $labels, 'data' => $data];
        });
    }

    /**
     * شناسه ۵ خبر آخر منتظر تأیید (فقط شناسه کش می‌شود؛ جدول با eager load رکوردها را می‌خواند)
     *
     * @return list<int>
     */
    public function pendingNewsIds(DashboardAudience $audience): array
    {
        return $this->remember('pending-news', $audience->cacheScope(), fn (): array => $this->ids(News::query()
            ->where('status', NewsStatus::Pending)
            ->when($audience->authorId() !== null, fn (Builder $query) => $query->where('author_id', $audience->authorId()))
            ->latest()
            ->limit(self::TABLE_ROWS)
            ->pluck('id')->all()));
    }

    /**
     * شناسه ۵ نظر آخر منتظر تأیید
     *
     * @return list<int>
     */
    public function pendingCommentIds(): array
    {
        return $this->remember('pending-comments', 'all', fn (): array => $this->ids(Comment::query()
            ->where('status', CommentStatus::Pending)
            ->latest()
            ->limit(self::TABLE_ROWS)
            ->pluck('id')->all()));
    }

    /**
     * وضعیت سرویس‌ها (محرمانه؛ فقط برای سردبیر و مدیر کل)
     *
     * @return list<ServiceItem>
     */
    public function servicesStatus(): array
    {
        return $this->remember('services', 'all', fn (): array => [
            $this->rssStatus(),
            $this->aiProviderStatus(),
            $this->priceSourcesStatus(),
            $this->backupStatus(),
            $this->queueItem(),
            $this->aiCostItem(),
        ]);
    }

    /**
     * کوئری آمار بازدید؛ برای خبرنگار فقط خبرهای خودش.
     * چرا فقط News: ردیابی بازدید چندریخت است و سهم خبرنگار فقط از بازدید خبرهای او معنا دارد.
     *
     * @return Builder<VisitDailyStat>
     */
    private function visitsQuery(DashboardAudience $audience): Builder
    {
        return VisitDailyStat::query()->when($audience->authorId() !== null, fn (Builder $query) => $query
            ->where('visitable_type', (new News)->getMorphClass())
            ->whereIn('visitable_id', News::query()->where('author_id', $audience->authorId())->select('id')));
    }

    /** @return ServiceItem */
    private function queueItem(): array
    {
        $queue = app(DashboardInsights::class)->queueStatus();

        return $this->item('queue', 'صف کارها', $queue['health'], $queue['summary']);
    }

    /**
     * هزینه‌ی هوش مصنوعی امروز نسبت به سقف روزانه؛ نوار پیشرفت دارد (meter = درصد مصرف).
     *
     * @return ServiceItem
     */
    private function aiCostItem(): array
    {
        $cost = $this->aiCost();
        $percent = $cost['budget'] > 0 ? (int) min(100, round($cost['spent'] / $cost['budget'] * 100)) : 0;
        $summary = PersianFormat::number($cost['spent'], 4).' دلار از سقف '.PersianFormat::number($cost['budget'], 2).' دلار';
        if ($cost['spent'] >= $cost['budget'] && $cost['budget'] > 0) {
            $summary .= ' — کارها تا فردا متوقف است';
        }

        $health = match (true) {
            $cost['spent'] <= 0.0 => ServiceHealth::NotConfigured,
            $cost['is_over_budget'] => ServiceHealth::Error,
            $percent >= 80 => ServiceHealth::Warning,
            default => ServiceHealth::Healthy,
        };

        return $this->item('ai_cost', 'هزینه هوش مصنوعی امروز', $health, $summary, [], $percent);
    }

    /** @return ServiceItem */
    private function rssStatus(): array
    {
        // هیچ فیدی ثبت نشده یعنی هنوز راه‌اندازی نشده، نه خرابی
        if (! RssFeed::query()->exists()) {
            return $this->item('rss', 'فیدهای RSS', ServiceHealth::NotConfigured, 'هنوز فیدی ثبت نشده');
        }

        $active = RssFeed::query()->where('is_active', true)->count();
        $failing = fn (): Builder => RssFeed::query()
            ->where('is_active', true)
            ->whereNotNull('last_error')
            ->where('last_error', '!=', '');
        $failingCount = $failing()->count();

        // LEFT(): متن خطا ممکن است خیلی بلند باشد؛ فقط ابتدای آن خوانده می‌شود
        $details = $failing()
            ->selectRaw('id, title, LEFT(last_error, ?) as last_error', [self::ERROR_SUMMARY_LENGTH * 2])
            ->orderBy('id')
            ->limit(self::MAX_LISTED_ERRORS)
            ->get()
            ->map(fn (RssFeed $feed): string => $feed->title.': '.$this->shorten((string) $feed->last_error))
            ->all();
        $details = array_values($details);

        $health = match (true) {
            $active === 0 => ServiceHealth::Warning,
            $failingCount === 0 => ServiceHealth::Healthy,
            $failingCount >= $active => ServiceHealth::Error,
            default => ServiceHealth::Warning,
        };

        $summary = $active === 0
            ? 'فید فعالی ثبت نشده'
            : PersianFormat::number($active).' فید فعال، '.PersianFormat::number($failingCount).' فید دارای خطا';

        return $this->item('rss', 'فیدهای RSS', $health, $summary, $details);
    }

    /**
     * سرویس هوش مصنوعی مستقل: تنظیم‌شده یا نه، ارائه‌دهنده‌ی فعال، و هشدار وقتی همه‌ی کارهای اخیر ناموفق بوده‌اند.
     * هیچ درخواست شبکه‌ای در داشبورد نمی‌رود (نتیجه ۵ دقیقه کش می‌شود)؛ آدرس و کلید مشترک هم هرگز نمایش داده نمی‌شوند.
     *
     * @return ServiceItem
     */
    private function aiProviderStatus(): array
    {
        $warning = app(AiReadiness::class)->warningWithoutNetwork();

        if (! app(AiServiceClient::class)->isConfigured()) {
            return $this->item('ai', 'هوش مصنوعی', ServiceHealth::NotConfigured, 'آدرس یا کلید سرویس در env تنظیم نشده', [(string) $warning]);
        }

        $provider = AiSettings::activeProvider();
        $summary = 'ارائه‌دهنده: '.(AiSettings::providerOptions()[$provider] ?? $provider).' / '.AiSettings::activeModel($provider);

        $recent = AiJob::query()->orderByDesc('id')->limit(5)->pluck('status');
        $allFailed = $recent->count() >= 3 && $recent->every(fn ($status): bool => $status === AiJobStatus::Failed);

        return match (true) {
            $allFailed => $this->item('ai', 'هوش مصنوعی', ServiceHealth::Warning, 'همه‌ی کارهای اخیر ناموفق بودند', $warning === null ? [$summary] : [$summary, $warning]),
            // ارائه‌دهنده‌ی واقعی با کلید نیست: خبر RSS فقط به‌صورت «متن خام منبع» (غیرقابل انتشار) ساخته می‌شود
            $warning !== null => $this->item('ai', 'هوش مصنوعی', ServiceHealth::Warning, $warning, [$summary]),
            default => $this->item('ai', 'هوش مصنوعی', ServiceHealth::Healthy, $summary),
        };
    }

    /** @return ServiceItem */
    private function priceSourcesStatus(): array
    {
        if (! PriceSource::query()->exists()) {
            return $this->item('price', 'منابع قیمت', ServiceHealth::NotConfigured, 'هنوز منبعی ثبت نشده');
        }

        $failing = fn (): Builder => PriceSource::query()
            ->where('is_active', true)
            ->whereNotNull('last_error')
            ->where('last_error', '!=', '');
        $failingCount = $failing()->count();

        $details = $failing()
            ->selectRaw('id, name, LEFT(last_error, ?) as last_error', [self::ERROR_SUMMARY_LENGTH * 2])
            ->orderBy('id')
            ->limit(self::MAX_LISTED_ERRORS)
            ->get()
            ->map(fn (PriceSource $source): string => $source->name.': '.$this->shorten((string) $source->last_error))
            ->all();
        $details = array_values($details);

        return $failingCount === 0
            ? $this->item('price', 'منابع قیمت', ServiceHealth::Healthy, 'منبع دارای خطا نداریم')
            : $this->item('price', 'منابع قیمت', ServiceHealth::Warning, PersianFormat::number($failingCount).' منبع دارای خطا', $details);
    }

    /**
     * وضعیت بکاپ بر اساس زمان‌بندی پنل و فهرست پشتیبان‌های واقعی (BackupSchedule):
     * اگر هر نوعِ روشن بعد از آخرین زمان برنامه‌ریزی‌شده‌اش (با مهلت) پشتیبان موفق نداشته باشد، «خطا» و هشدار دارد.
     * هر خطای دیسک یا تنظیمات نباید داشبورد را خراب کند، پس به وضعیت «هشدار» تبدیل می‌شود.
     *
     * @return ServiceItem
     */
    private function backupStatus(): array
    {
        try {
            $schedule = app(BackupSchedule::class);
            $labels = [SiteBackupBuilder::TYPE_FULL => 'کامل', SiteBackupBuilder::TYPE_DB => 'فقط دیتابیس'];
            $newest = null;
            $overdue = [];
            $enabled = 0;

            foreach ($labels as $type => $label) {
                $last = $schedule->lastSuccess($type);
                $last !== null && ($newest === null || $last->gt($newest)) && $newest = $last;

                if (! $schedule->job($type)['enabled']) {
                    continue;
                }
                $enabled++;
                $schedule->isOverdue($type) && $overdue[] = $label;
            }

            // هنوز هیچ پشتیبانی نیست: سایت تازه (خاکستری)، یا نوبت گذشته ولی نساخته (هشدار)؛ «خطا» فقط وقتی پشتیبانِ قدیمی هست و تازه نشده
            if ($newest === null) {
                return match (true) {
                    $enabled === 0 => $this->item('backup', 'آخرین بکاپ', ServiceHealth::NotConfigured, 'زمان‌بندی پشتیبان‌گیری خاموش است'),
                    $overdue !== [] => $this->item('backup', 'آخرین بکاپ', ServiceHealth::Warning, 'هنوز بکاپی ثبت نشده و پشتیبان‌گیری عقب افتاده است: '.implode('، ', $overdue)),
                    default => $this->item('backup', 'آخرین بکاپ', ServiceHealth::NotConfigured, 'هنوز بکاپی ثبت نشده'),
                };
            }

            if ($overdue !== []) {
                return $this->item('backup', 'آخرین بکاپ', ServiceHealth::Error, 'پشتیبان‌گیری عقب افتاده است: '.implode('، ', $overdue), ['آخرین پشتیبان موفق: '.PersianFormat::ago($newest)]);
            }

            return $this->item('backup', 'آخرین بکاپ', ServiceHealth::Healthy, PersianFormat::ago($newest).' ('.PersianFormat::dateTime($newest).')');
        } catch (Throwable $exception) {
            Log::warning('Dashboard backup status check failed: '.$exception->getMessage());

            return $this->item('backup', 'آخرین بکاپ', ServiceHealth::Warning, 'خواندن وضعیت بکاپ ممکن نیست');
        }
    }

    /**
     * @param  list<string>  $details
     * @return ServiceItem
     */
    private function item(string $key, string $label, ServiceHealth $health, string $summary, array $details = [], ?int $meter = null): array
    {
        return ['key' => $key, 'label' => $label, 'health' => $health, 'summary' => $summary, 'details' => $details, 'meter' => $meter];
    }

    /**
     * تبدیل نتیجه pluck شناسه به فهرست عدد صحیح
     *
     * @param  array<array-key, mixed>  $ids
     * @return list<int>
     */
    private function ids(array $ids): array
    {
        return array_values(array_map(fn (mixed $id): int => (int) $id, $ids));
    }

    /** خطا را تک‌خطی و کوتاه می‌کند؛ escape در Blade انجام می‌شود */
    private function shorten(string $error): string
    {
        return Str::limit((string) preg_replace('/\s+/u', ' ', trim($error)), self::ERROR_SUMMARY_LENGTH);
    }

    /**
     * کش ۵ دقیقه‌ای با کلید شامل محدوده (کل یا شناسه نویسنده)
     *
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    private function remember(string $name, string $scope, Closure $callback): mixed
    {
        return Cache::remember("ava:dashboard:{$name}:{$scope}", self::CACHE_TTL, $callback);
    }
}
