<?php

namespace App\Services\Dashboard;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Enums\ServiceHealth;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ContactMessage;
use App\Models\News;
use App\Models\User;
use App\Support\ActivityLabels;
use App\Support\PersianFormat;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Spatie\Activitylog\Models\Activity;
use Throwable;

/**
 * داده‌ی بخش‌های تازه‌ی داشبورد (کارت‌های روند، کارهای من، نمودارها، فهرست‌های روز، فعالیت).
 *
 * چرا کنار DashboardStats: آن سرویس کارت‌ها و وضعیت سرویس‌ها را دارد؛ این‌جا بقیه‌ی بخش‌ها می‌آید تا هر فایل کوچک بماند.
 * همه‌چیز (جز «کارهای من» که باید زنده باشد) ۵ دقیقه کش می‌شود. روزها به وقت app timezone حساب می‌شوند.
 * هر خروجی داده‌ی ساده است و خودش هیچ آدرس Filament نمی‌سازد؛ آدرس‌ها را ویجت‌ها اضافه می‌کنند.
 */
class DashboardInsights
{
    public const CACHE_TTL = DashboardStats::CACHE_TTL;

    /** روزهای روند کارت‌ها */
    public const SPARK_DAYS = 7;

    /** تعداد ردیف فهرست‌ها */
    public const LIST_ROWS = 5;

    /** تعداد فعالیت اخیر */
    public const ACTIVITY_ROWS = 10;

    /** سهم‌های بیش از این تعداد دسته در «سایر» جمع می‌شوند */
    public const CATEGORY_SLICES = 6;

    /** پنجره‌ی نمودار سهم دسته‌ها (روز) */
    public const CATEGORY_DAYS = 30;

    public function __construct(private readonly DashboardStats $stats) {}

    /**
     * کارت‌های خلاصه با روند ۷ روزه.
     * tone: good (سبز)، warn (زرد)، bad (قرمز)، neutral (سرمه‌ای)؛ تغییر نسبت به دیروز فقط برای بازدید.
     *
     * @return list<array{key: string, label: string, value: int, change: float|null, series: list<int>, tone: string}>
     */
    public function summary(DashboardAudience $audience): array
    {
        return $this->remember('summary', $audience->cacheScope().($audience->canSeeComments ? '-c' : ''), function () use ($audience): array {
            $visits = $this->stats->visitsChart($audience)['data'];
            $today = (int) end($visits);
            $yesterday = (int) ($visits[count($visits) - 2] ?? 0);
            // دیروزِ صفر درصد معنا ندارد؛ null یعنی «مقایسه ممکن نیست»
            $change = $yesterday > 0 ? round(($today - $yesterday) / $yesterday * 100, 1) : null;

            $overview = $this->stats->overview($audience);
            $published = $this->publishedSeries($audience);

            $cards = [
                ['key' => 'visits', 'label' => 'بازدید امروز', 'value' => $overview['visits_today'], 'change' => $change, 'series' => $visits, 'tone' => $change === null || $change >= 0 ? 'good' : 'bad'],
                ['key' => 'published', 'label' => 'خبر منتشرشده امروز', 'value' => $overview['published_today'], 'change' => null, 'series' => $published, 'tone' => 'neutral'],
                ['key' => 'pending_news', 'label' => 'منتظر تأیید', 'value' => $overview['pending_news'], 'change' => null, 'series' => [], 'tone' => $this->backlogTone($overview['pending_news'])],
            ];

            if ($audience->canSeeComments) {
                $pending = Comment::query()->where('status', CommentStatus::Pending)->count();
                $cards[] = ['key' => 'pending_comments', 'label' => 'نظرات منتظر', 'value' => $pending, 'change' => null, 'series' => [], 'tone' => $this->backlogTone($pending)];
            }

            return $cards;
        });
    }

    /**
     * «کارهای من»: شمارنده‌های زنده (کش ندارد، چون با هر اقدام باید فوراً کم شوند).
     * هر مورد فقط وقتی می‌آید که کاربر دسترسی لازم را دارد.
     *
     * @return list<array{key: string, label: string, count: int, tone: string}>
     */
    public function tasks(DashboardAudience $audience, bool $canContacts): array
    {
        $news = fn (): Builder => News::query()
            ->when($audience->authorId() !== null, fn (Builder $query) => $query->where('author_id', $audience->authorId()));

        $pending = $news()->where('status', NewsStatus::Pending)->count();
        // «نیاز به آپلود»: خبر منتشرنشده‌ای که هنوز تصویر اصلی ندارد (خبر منتشرشده همیشه تصویر دارد)
        $needsImage = $news()->whereNull('featured_media_id')->whereIn('status', [NewsStatus::Draft, NewsStatus::Pending, NewsStatus::Scheduled, NewsStatus::Rejected])->count();

        $tasks = [
            ['key' => 'pending_news', 'label' => 'خبرهای منتظر تأیید', 'count' => $pending, 'tone' => $this->backlogTone($pending)],
            ['key' => 'needs_image', 'label' => 'خبرهای نیازمند آپلود تصویر', 'count' => $needsImage, 'tone' => $needsImage > 0 ? 'warn' : 'good'],
        ];

        if ($audience->canSeeComments) {
            $comments = Comment::query()->where('status', CommentStatus::Pending)->count();
            $tasks[] = ['key' => 'pending_comments', 'label' => 'نظرهای منتظر تأیید', 'count' => $comments, 'tone' => $this->backlogTone($comments)];
        }

        if ($canContacts) {
            $unread = ContactMessage::query()->where('is_read', false)->count();
            $tasks[] = ['key' => 'unread_contacts', 'label' => 'پیام‌های تماس خوانده‌نشده', 'count' => $unread, 'tone' => $this->backlogTone($unread)];
        }

        return $tasks;
    }

    /**
     * بازدید روزانه‌ی ۷ یا ۳۰ روز اخیر (سراسری؛ فقط دبیر به بالا).
     *
     * @return array{labels: list<string>, data: list<int>}
     */
    public function visitsSeries(int $days): array
    {
        return $this->remember('visits-series', (string) $days, function () use ($days): array {
            $first = CarbonImmutable::now()->startOfDay()->subDays($days - 1);

            /** @var array<string, int|string> $totals */
            $totals = DB::table('visit_daily_stats')
                ->where('visitable_type', News::class)
                ->where('date', '>=', $first->toDateString())
                ->groupBy('date')
                ->selectRaw('date, SUM(views) as total')
                ->pluck('total', 'date')
                ->all();

            $labels = [];
            $data = [];
            for ($offset = 0; $offset < $days; $offset++) {
                $day = $first->addDays($offset);
                // برچسب ۳۰ روزه کوتاه (روز/ماه)، ۷ روزه با نام روز هفته
                $labels[] = $days <= 7 ? PersianFormat::weekdayLabel($day) : PersianFormat::date($day, 'm/d');
                $data[] = (int) ($totals[$day->toDateString()] ?? 0);
            }

            return ['labels' => $labels, 'data' => $data];
        });
    }

    /**
     * پربازدیدترین خبرهای امروز یا ۷ روز اخیر.
     *
     * @param  'today'|'week'  $period
     * @return list<array{id: int, title: string, views: int}>
     */
    public function topNews(string $period): array
    {
        return $this->remember('top-news', $period, function () use ($period): array {
            $today = CarbonImmutable::now()->startOfDay();
            $from = $period === 'today' ? $today : $today->subDays(self::SPARK_DAYS - 1);

            $totals = DB::table('visit_daily_stats')
                ->where('visitable_type', News::class)
                ->where('date', '>=', $from->toDateString())
                ->groupBy('visitable_id')
                ->selectRaw('visitable_id, SUM(views) as total')
                ->orderByDesc('total')
                ->limit(self::LIST_ROWS * 2)
                ->pluck('total', 'visitable_id');

            // یک کوئری برای عنوان‌ها؛ خبر حذف‌شده از فهرست می‌افتد
            $titles = News::query()->whereIn('id', $totals->keys()->all())->get(['id', 'title'])->keyBy('id');

            $rows = [];
            foreach ($totals as $id => $total) {
                $news = $titles->get((int) $id);
                if ($news instanceof News) {
                    $rows[] = ['id' => $news->id, 'title' => $news->getTranslation('title', 'fa'), 'views' => (int) $total];
                }
            }

            return array_slice($rows, 0, self::LIST_ROWS);
        });
    }

    /**
     * خبرهای زمان‌بندی‌شده برای انتشار امروز.
     *
     * @return list<array{id: int, title: string, time: string}>
     */
    public function scheduledToday(): array
    {
        return $this->remember('scheduled-today', 'all', function (): array {
            $start = CarbonImmutable::now()->startOfDay();

            return array_values(News::query()
                ->where('status', NewsStatus::Scheduled)
                ->whereBetween('published_at', [$start, $start->endOfDay()])
                ->orderBy('published_at')
                ->limit(self::LIST_ROWS * 2)
                ->get(['id', 'title', 'published_at'])
                ->map(fn (News $news): array => [
                    'id' => $news->id,
                    'title' => (string) $news->getTranslation('title', 'fa'),
                    'time' => PersianFormat::digits($news->published_at?->format('H:i') ?? ''),
                ])
                ->all());
        });
    }

    /**
     * سهم بازدید هر دسته در ۳۰ روز اخیر؛ دسته‌های کم‌بازدید در «سایر» جمع می‌شوند.
     *
     * @return array{labels: list<string>, data: list<int>}
     */
    public function categoryShare(): array
    {
        return $this->remember('category-share', 'all', function (): array {
            $from = CarbonImmutable::now()->startOfDay()->subDays(self::CATEGORY_DAYS - 1);

            $totals = DB::table('visit_daily_stats as v')
                ->join('news as n', fn ($join) => $join->on('n.id', '=', 'v.visitable_id')->where('v.visitable_type', News::class))
                ->where('v.date', '>=', $from->toDateString())
                ->groupBy('n.category_id')
                ->selectRaw('n.category_id, SUM(v.views) as total')
                ->orderByDesc('total')
                ->pluck('total', 'category_id');

            $names = Category::withTrashed()->whereIn('id', $totals->keys()->all())->get(['id', 'name'])->keyBy('id');

            $labels = [];
            $data = [];
            $other = 0;
            foreach ($totals as $categoryId => $total) {
                if (count($labels) >= self::CATEGORY_SLICES) {
                    $other += (int) $total;

                    continue;
                }
                $category = $names->get((int) $categoryId);
                $labels[] = $category instanceof Category ? $category->getTranslation('name', 'fa') : 'نامشخص';
                $data[] = (int) $total;
            }

            if ($other > 0) {
                $labels[] = 'سایر';
                $data[] = $other;
            }

            return ['labels' => $labels, 'data' => $data];
        });
    }

    /**
     * وضعیت صف: کارهای منتظر و ناموفق. با صف همزمان (sync/null) کارگر لازم نیست، پس «تنظیم نشده».
     *
     * @return array{health: ServiceHealth, summary: string}
     */
    public function queueStatus(): array
    {
        return $this->remember('queue', 'all', function (): array {
            $driver = (string) config('queue.default');
            if (in_array($driver, ['sync', 'null'], true)) {
                return ['health' => ServiceHealth::NotConfigured, 'summary' => 'صف همزمان است؛ کارگر صف لازم نیست'];
            }

            try {
                $pending = Queue::size();
                $failedTable = (string) config('queue.failed.table', 'failed_jobs');
                $failed = Schema::hasTable($failedTable) ? DB::table($failedTable)->count() : 0;
            } catch (Throwable) {
                return ['health' => ServiceHealth::Warning, 'summary' => 'خواندن وضعیت صف ممکن نیست'];
            }

            $health = match (true) {
                $failed >= 10 => ServiceHealth::Error,
                $failed > 0 || $pending > 200 => ServiceHealth::Warning,
                default => ServiceHealth::Healthy,
            };

            return ['health' => $health, 'summary' => PersianFormat::number($pending).' کار در انتظار، '.PersianFormat::number($failed).' کار ناموفق'];
        });
    }

    /**
     * آخرین فعالیت‌های کارکنان از لاگ فعالیت.
     *
     * @return list<array{who: string, what: string, type: string, when: string}>
     */
    public function recentActivity(): array
    {
        return $this->remember('activity', 'all', function (): array {
            return array_values(Activity::query()
                ->where('causer_type', (new User)->getMorphClass())
                ->with('causer:id,name')
                ->orderByDesc('id')
                ->limit(self::ACTIVITY_ROWS)
                ->get()
                ->map(fn (Activity $activity): array => [
                    'who' => $activity->causer instanceof User ? $activity->causer->name : '—',
                    'what' => (string) $activity->description,
                    'type' => ActivityLabels::type($activity->log_name),
                    'when' => PersianFormat::ago($activity->created_at),
                ])
                ->all());
        });
    }

    /**
     * تعداد خبر منتشرشده در هر یک از ۷ روز اخیر (برای روند کارت).
     *
     * @return list<int>
     */
    private function publishedSeries(DashboardAudience $audience): array
    {
        $first = CarbonImmutable::now()->startOfDay()->subDays(self::SPARK_DAYS - 1);

        /** @var array<string, int|string> $totals */
        $totals = News::query()->toBase()
            ->when($audience->authorId() !== null, fn ($query) => $query->where('author_id', $audience->authorId()))
            ->where('status', NewsStatus::Published->value)
            ->whereNull('deleted_at')
            ->where('published_at', '>=', $first)
            ->groupByRaw('DATE(published_at)')
            ->selectRaw('DATE(published_at) as day, COUNT(*) as total')
            ->pluck('total', 'day')
            ->all();

        $series = [];
        for ($offset = 0; $offset < self::SPARK_DAYS; $offset++) {
            $series[] = (int) ($totals[$first->addDays($offset)->toDateString()] ?? 0);
        }

        return $series;
    }

    /** صف انتظار: خالی سبز، تا ۵ مورد زرد، بیشتر قرمز */
    private function backlogTone(int $count): string
    {
        return match (true) {
            $count === 0 => 'good',
            $count <= 5 => 'warn',
            default => 'bad',
        };
    }

    /**
     * @template TValue
     *
     * @param  Closure(): TValue  $callback
     * @return TValue
     */
    private function remember(string $name, string $scope, Closure $callback): mixed
    {
        return Cache::remember("ava:dashboard:insight:{$name}:{$scope}", self::CACHE_TTL, $callback);
    }
}
