<?php

namespace App\Services\Stats;

use App\Models\News;
use App\Models\PageVisit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * ثبت بازدید یک خبر: ردیف خام (page_visits)، شمارنده‌ی روزانه (visit_daily_stats) و views_count خود خبر.
 *
 * چرا «یک بازدید برای هر بازدیدکننده در ۳۰ دقیقه»: رفرش پشت‌سرهم آمار را باد نمی‌کند.
 * چرا افزایش با کوئری خام: views_count با هر بازدید عوض می‌شود و نباید رویداد مدل (کش، نسخه، updated_at) را فعال کند.
 */
class VisitRecorder
{
    /** فاصله‌ی حداقل بین دو بازدید شمارش‌شده‌ی یک بازدیدکننده روی یک خبر (دقیقه) */
    public const REPEAT_WINDOW_MINUTES = 30;

    /** @return bool true اگر بازدید شمارش شد */
    public function record(int $newsId, string $visitorHash, string $path, ?string $referrerHost, CarbonInterface $at): bool
    {
        return DB::transaction(function () use ($newsId, $visitorHash, $path, $referrerHost, $at): bool {
            $own = PageVisit::query()
                ->where('visitable_type', News::class)->where('visitable_id', $newsId)
                ->where('visitor_hash', $visitorHash);

            if ((clone $own)->where('visited_at', '>=', $at->copy()->subMinutes(self::REPEAT_WINDOW_MINUTES))->exists()) {
                return false;
            }

            // اولین بازدید این بازدیدکننده در این روز؟ (برای «بازدیدکننده‌ی یکتا»)
            $firstToday = ! (clone $own)->where('visited_at', '>=', $at->copy()->startOfDay())->exists();

            PageVisit::create([
                'visitable_type' => News::class,
                'visitable_id' => $newsId,
                'path' => mb_substr($path, 0, 500),
                'visitor_hash' => $visitorHash,
                'referrer' => $referrerHost,
                'visited_at' => $at,
            ]);

            DB::table('visit_daily_stats')->upsert(
                [['visitable_type' => News::class, 'visitable_id' => $newsId, 'date' => $at->toDateString(), 'views' => 1, 'unique_visitors' => $firstToday ? 1 : 0]],
                ['visitable_type', 'visitable_id', 'date'],
                ['views' => DB::raw('views + 1'), 'unique_visitors' => DB::raw('unique_visitors + '.($firstToday ? 1 : 0))],
            );

            DB::table('news')->where('id', $newsId)->increment('views_count');

            return true;
        });
    }
}
