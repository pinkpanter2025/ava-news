<?php

namespace App\Services\Seo;

use App\Models\News;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * محاسبه و ذخیره‌ی seo_score و seo_issues (نسخه‌ی فارسی) روی خبر.
 *
 * چرا با کوئری مستقیم (بدون save): امتیاز داده‌ی مشتق‌شده است؛ ذخیره‌ی آن نباید نسخه‌ی تاریخچه، لاگ فعالیت، کش سایت
 * یا updated_at بسازد و observer را دوباره صدا بزند (حلقه).
 */
class NewsSeoScorer
{
    /** کلید کش آخرین محاسبه‌ی گروهی (برای نمایش در صفحه‌ی بهینه‌ساز) */
    public const RUN_CACHE_KEY = 'ava:seo:recalculation';

    /** هر چند خبر در هر قدم صف */
    public const CHUNK_SIZE = 200;

    public function __construct(
        private readonly SeoAnalyzer $analyzer,
        private readonly NewsSeoInputFactory $inputs,
    ) {}

    /** گزارش نسخه‌ی فارسی یک خبر (بدون ذخیره) */
    public function report(News $news, ?int $tagCount = null): SeoReport
    {
        return $this->analyzer->analyze($this->inputs->fromNews($news, 'fa', $tagCount));
    }

    /** محاسبه و ذخیره‌ی امتیاز یک خبر */
    public function refresh(News $news, ?int $tagCount = null): SeoReport
    {
        $report = $this->report($news, $tagCount);

        $this->store($news, $report);

        return $report;
    }

    /**
     * یک قدم از محاسبه‌ی گروهی: خبرهای بعد از $afterId (به ترتیب شناسه).
     *
     * @return array{last: int, count: int}|null آخرین شناسه و تعداد پردازش‌شده؛ null یعنی خبری نمانده
     */
    public function refreshChunk(int $afterId): ?array
    {
        /** @var Collection<int, News> $batch */
        $batch = News::query()
            ->where('id', '>', $afterId)
            ->orderBy('id')
            ->limit(self::CHUNK_SIZE)
            ->withCount('tags')
            ->with('featuredMedia')
            ->get();

        foreach ($batch as $news) {
            $this->refresh($news, (int) $news->getAttribute('tags_count'));
        }

        $last = $batch->last();

        return $last === null ? null : ['last' => (int) $last->getKey(), 'count' => $batch->count()];
    }

    /** @param  array<string, mixed>  $state */
    public function markRun(array $state): void
    {
        Cache::put(self::RUN_CACHE_KEY, $state, now()->addDays(30));
    }

    /** @return array<string, mixed>|null */
    public function lastRun(): ?array
    {
        $run = Cache::get(self::RUN_CACHE_KEY);

        return is_array($run) ? $run : null;
    }

    private function store(News $news, SeoReport $report): void
    {
        $failed = $report->failedKeys();

        // toBase(): بدون رویداد مدل و بدون updated_at؛ json دستی چون cast در کوئری خام اعمال نمی‌شود
        News::withTrashed()->whereKey($news->getKey())->toBase()->update([
            'seo_score' => $report->score,
            'seo_issues' => json_encode($failed, JSON_UNESCAPED_UNICODE),
        ]);

        // نمونه‌ی در حافظه هم تازه شود، بدون اینکه تغییرهای ذخیره‌نشده‌ی دیگر فیلدها «تمیز» حساب شوند
        $news->forceFill(['seo_score' => $report->score, 'seo_issues' => $failed])->syncOriginalAttributes(['seo_score', 'seo_issues']);
    }
}
