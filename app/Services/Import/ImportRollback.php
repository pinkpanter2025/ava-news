<?php

namespace App\Services\Import;

use App\Models\Category;
use App\Models\Comment;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\News;
use App\Models\Page;
use App\Models\Redirect;
use App\Models\Tag;
use App\Models\User;
use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Activitylog\Support\ActivityLogStatus;

/**
 * برگرداندن یک ورود (ava:import-rollback): فقط چیزهایی پاک می‌شود که همان دسته ساخته است (created=true).
 *
 * قواعد ایمنی:
 * - دسته، برچسب و نویسنده‌ای که بعد از ورود جای دیگری استفاده شده، پاک نمی‌شود.
 * - فایل‌های رسانه‌ی ساخته‌شده هرگز پاک نمی‌شوند (قانون حفظ فایل‌های آپلودی)؛ فقط از متن خبرهای پاک‌شده جدا می‌شوند و در کتابخانه‌ی رسانه می‌مانند.
 * - داده‌ی هم‌نام که از قبل بود (created=false) فقط از نگاشت برمی‌خیزد.
 */
class ImportRollback
{
    /**
     * @return array<string, int> نوع ← شمار پاک‌شده (در dry-run: شماری که پاک می‌شد)
     *
     * @throws RuntimeException
     */
    public function run(ImportBatch $batch, bool $dryRun): array
    {
        if ($batch->status === ImportBatch::ROLLED_BACK) {
            throw new RuntimeException('این دسته قبلاً برگردانده شده است.');
        }
        if ($batch->status === ImportBatch::RUNNING) {
            throw new RuntimeException('این دسته هنوز در حال اجراست.');
        }

        /** @var Closure(string): list<int> $ids */
        $ids = fn (string $entity): array => ImportMapEntry::query()->where('batch_id', $batch->id)->where('entity', $entity)->where('created', true)->pluck('target_id')->map(fn ($id): int => (int) $id)->values()->all();
        $result = array_fill_keys(['redirect', 'comment', 'news', 'tag', 'page', 'category', 'user'], 0);

        $logging = app(ActivityLogStatus::class);
        $wasDisabled = $logging->disabled();
        $logging->disable();

        try {
            $work = function () use ($ids, &$result, $dryRun): void {
                $result['redirect'] = $this->count(Redirect::query()->whereIn('id', $ids('redirect')), $dryRun);
                // نظرها با پاک شدن خبر هم می‌روند (cascade)؛ جدا شمرده می‌شوند
                $result['comment'] = $this->count(Comment::query()->whereIn('id', $ids('comment')), $dryRun);

                $newsIds = $ids('news');
                $result['news'] = $dryRun ? News::query()->withTrashed()->whereIn('id', $newsIds)->count() : $this->forceDeleteNews($newsIds);

                $tagIds = $ids('tag');
                $result['tag'] = $this->count(Tag::query()->whereIn('id', $tagIds)->whereDoesntHave('news'), $dryRun);
                $result['page'] = $this->count(Page::query()->withTrashed()->whereIn('id', $ids('page')), $dryRun, force: true);

                // دسته‌های تازه‌ساخته: فرزند را اول، و فقط اگر خبر یا فرزندی نمانده
                $categoryIds = $ids('category');
                $result['category'] = $this->deleteUnusedCategories($categoryIds, $dryRun);

                // نویسنده‌ای که خبر دیگری (حتی حذف‌نرم‌شده) از ورودی دیگر یا دستی دارد، می‌ماند
                $result['user'] = $this->count(User::query()->whereIn('id', $ids('user'))->whereNotIn('id', News::query()->withTrashed()->whereNotNull('author_id')->select('author_id')), $dryRun);
            };

            if ($dryRun) {
                $work();
            } else {
                DB::transaction(function () use ($work, $batch): void {
                    $work();
                    // فقط ردیف‌های همین دسته؛ نگاشت داده‌ای که پاک نشد (استفاده‌شده در جای دیگر) هم برداشته می‌شود تا دوباره قابل ورود باشد
                    ImportMapEntry::query()->where('batch_id', $batch->id)->where('created', true)->where('entity', '!=', 'media')->delete();
                    $batch->forceFill(['status' => ImportBatch::ROLLED_BACK, 'rolled_back_at' => now()])->save();
                });
            }
        } finally {
            if (! $wasDisabled) {
                $logging->enable();
            }
        }

        if (! $dryRun) {
            app(SiteCache::class)->forgetAll();
            PageCache::flush();
            activity('system')->event('import_rollback')->withProperties(['batch' => $batch->id] + $result)->log('برگرداندن ورود داده (دسته '.$batch->id.')');
        }

        return $result;
    }

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     */
    private function count(Builder $query, bool $dryRun, bool $force = false): int
    {
        if ($dryRun) {
            return (int) $query->count();
        }

        $deleted = 0;
        foreach ($query->get() as $model) {
            $force ? $model->forceDelete() : $model->delete();
            $deleted++;
        }

        return $deleted;
    }

    /** @param list<int> $ids */
    private function forceDeleteNews(array $ids): int
    {
        $deleted = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach (News::query()->withTrashed()->whereIn('id', $chunk)->get() as $news) {
                $news->forceDelete();
                $deleted++;
            }
        }

        return $deleted;
    }

    /** @param list<int> $ids */
    private function deleteUnusedCategories(array $ids, bool $dryRun): int
    {
        $count = 0;
        // فرزندها اول (بیشترین عمق)؛ با چند دور ساده
        for ($round = 0; $round < 3; $round++) {
            $candidates = Category::query()->withTrashed()->whereIn('id', $ids)
                ->whereDoesntHave('news')
                ->whereDoesntHave('children')
                ->get();

            foreach ($candidates as $category) {
                if (! $dryRun) {
                    $category->forceDelete();
                }
                $count++;
                $ids = array_values(array_diff($ids, [(int) $category->getKey()]));
            }

            if ($candidates->isEmpty() || $dryRun) {
                break;
            }
        }

        return $count;
    }
}
