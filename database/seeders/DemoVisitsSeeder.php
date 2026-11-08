<?php

namespace Database\Seeders;

use App\Models\News;
use App\Models\PageVisit;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * بازدید نمونه‌ی خبرهای نمونه (مستقیم در جدول، بدون صف) برای دیدن «داغ‌ترین»، «پربازدیدترین» و نمودار داشبورد.
 *
 * پخش زمانی: چند خبر در ۲۴ ساعت اخیر، چند خبر در ۲ تا ۷ روز اخیر و بقیه کم‌بازدید در ۳۰ روز.
 * visitor_hash ها با پیشوند demo- ساخته می‌شوند تا پاک‌سازی دقیق باشد. اجرای دوباره چیزی اضافه نمی‌کند.
 */
class DemoVisitsSeeder extends Seeder
{
    public const HASH_PREFIX = 'demo-';

    private const HOT_NEWS = 4;

    private const WEEK_NEWS = 5;

    public function run(): void
    {
        if (! DemoNewsSeeder::isAllowed()) {
            return;
        }

        // خبر نمونه‌ای که هنوز بازدید نمونه ندارد؛ اجرای دوباره فقط خبرهای تازه را پر می‌کند
        $seeded = PageVisit::query()->where('visitor_hash', 'like', self::HASH_PREFIX.'%')->distinct()->pluck('visitable_id')->all();
        $firstRun = $seeded === [];
        $news = News::query()->published()->where('slug->fa', 'like', DemoNewsSeeder::SLUG_PREFIX.'%')->whereNotIn('id', $seeded)->orderBy('id')->get(['id']);

        if ($news->isEmpty()) {
            $this->command?->info('بازدید نمونه از قبل وجود دارد.');

            return;
        }

        $visits = [];

        foreach ($news->values() as $index => $item) {
            if (! $firstRun) {
                // خبر تازه (بین‌الملل، چندرسانه‌ای): چند ده بازدید در ۷ روز اخیر
                $this->spread($visits, $item->id, mt_rand(12, 40), now()->subDays(7), now()->subMinutes(30));

                continue;
            }

            // خبرهای «داغ»: بازدید زیاد در ۲۴ ساعت اخیر + کمی در روزهای قبل
            if ($index < self::HOT_NEWS) {
                $this->spread($visits, $item->id, 70 + $index * 15, now()->subHours(23), now());
                $this->spread($visits, $item->id, 15, now()->subDays(6), now()->subHours(25));
            } elseif ($index < self::HOT_NEWS + self::WEEK_NEWS) {
                // خبرهای «پربازدیدترین»: بازدید زیاد بین ۲ تا ۷ روز قبل
                $this->spread($visits, $item->id, 45 + $index * 6, now()->subDays(7), now()->subDays(2));
            }

            // پس‌زمینه‌ی کم برای همه، پخش در ۳۰ روز (نمودار داشبورد)
            $this->spread($visits, $item->id, mt_rand(3, 14), now()->subDays(30), now()->subHours(1));
        }

        $this->store($visits);
        $this->command?->info(count($visits).' بازدید نمونه ساخته شد.');
    }

    /**
     * @param  list<array{news: int, at: CarbonInterface, hash: string}>  $visits
     */
    private function spread(array &$visits, int $newsId, int $count, CarbonInterface $from, CarbonInterface $to): void
    {
        $range = max(1, (int) $from->diffInSeconds($to, true));

        for ($i = 0; $i < $count; $i++) {
            $at = $from->copy()->addSeconds(mt_rand(0, $range));
            // کمی تکرار بازدیدکننده تا «یکتا» با «کل» فرق کند
            $hash = self::HASH_PREFIX.md5($newsId.'-'.(mt_rand(0, 9) < 2 ? 'repeat-'.mt_rand(1, 5) : $at->timestamp.'-'.$i));
            $visits[] = ['news' => $newsId, 'at' => $at, 'hash' => $hash];
        }
    }

    /** @param list<array{news: int, at: CarbonInterface, hash: string}> $visits */
    private function store(array $visits): void
    {
        $rows = array_map(fn (array $visit): array => [
            'visitable_type' => News::class,
            'visitable_id' => $visit['news'],
            'path' => '/news/'.$visit['news'],
            'visitor_hash' => $visit['hash'],
            'referrer' => null,
            'visited_at' => $visit['at'],
        ], $visits);

        DB::transaction(function () use ($rows, $visits): void {
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('page_visits')->insert($chunk);
            }

            // آمار روزانه: کل بازدید و بازدیدکننده‌ی یکتا برای هر خبر و روز
            $daily = [];
            foreach ($visits as $visit) {
                $key = $visit['news'].'|'.$visit['at']->toDateString();
                $daily[$key]['news'] = $visit['news'];
                $daily[$key]['date'] = $visit['at']->toDateString();
                $daily[$key]['hashes'][$visit['hash']] = true;
                $daily[$key]['views'] = ($daily[$key]['views'] ?? 0) + 1;
            }

            $statRows = array_map(fn (array $day): array => [
                'visitable_type' => News::class,
                'visitable_id' => $day['news'],
                'date' => $day['date'],
                'views' => $day['views'],
                'unique_visitors' => count($day['hashes']),
            ], array_values($daily));

            foreach (array_chunk($statRows, 500) as $chunk) {
                DB::table('visit_daily_stats')->upsert($chunk, ['visitable_type', 'visitable_id', 'date'], ['views', 'unique_visitors']);
            }

            // شمارنده‌ی کل هر خبر با بازدیدهای ساخته‌شده هماهنگ می‌شود (کوئری خام: رویداد مدل و کش فعال نشود)
            foreach (array_count_values(array_column($visits, 'news')) as $newsId => $count) {
                DB::table('news')->where('id', $newsId)->increment('views_count', $count);
            }
        });
    }
}
