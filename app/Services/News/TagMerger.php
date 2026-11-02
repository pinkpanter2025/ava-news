<?php

namespace App\Services\News;

use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\SiteCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * ادغام دو برچسب: خبرهای برچسب منبع به برچسب مقصد می‌روند (بدون تکرار) و برچسب منبع حذف می‌شود.
 *
 * چرا همه در یک تراکنش: نیمه‌کاره ماندن (خبرها منتقل شده ولی منبع هنوز هست، یا برعکس) تاریخچه برچسب خبرها را خراب می‌کرد.
 * چرا حذف منبع مجاز است: بعد از انتقال هیچ خبری ندارد، پس قفل «برچسب دارای خبر حذف نمی‌شود» برقرار می‌ماند.
 * انتقال با یک کوئری مستقیم روی جدول واسط انجام می‌شود (هزاران خبر = یک کوئری)؛ چون رویداد مدل ندارد،
 * کش سایت صریحاً پاک می‌شود.
 */
class TagMerger
{
    public function __construct(private readonly SiteCache $cache) {}

    /**
     * @return int تعداد خبرهایی که واقعاً به مقصد منتقل شدند (خبرهایی که از قبل هر دو را داشتند حساب نمی‌شوند)
     *
     * @throws AdminActionException
     */
    public function merge(Tag $source, Tag $target, User $actor): int
    {
        if (! Gate::forUser($actor)->allows('merge', $source)) {
            throw new AdminActionException('شما اجازه ادغام برچسب‌ها را ندارید.');
        }

        if ($source->getKey() === $target->getKey()) {
            throw new AdminActionException('برچسب مقصد باید با برچسب مبدأ فرق داشته باشد.');
        }

        $moved = DB::transaction(function () use ($source, $target, $actor): int {
            // قفل هر دو برچسب: دو ادغام هم‌زمان نباید روی هم بنویسند
            $locked = Tag::query()->whereKey([$source->getKey(), $target->getKey()])->lockForUpdate()->get()->keyBy('id');
            $sourceTag = $locked->get($source->getKey());
            $targetTag = $locked->get($target->getKey());

            if ($sourceTag === null || $targetTag === null) {
                throw new AdminActionException('یکی از برچسب‌ها دیگر وجود ندارد.');
            }

            $alreadyOnTarget = DB::table('news_tag')->select('news_id')->where('tag_id', $targetTag->getKey());

            $moved = DB::table('news_tag')->insertUsing(
                ['news_id', 'tag_id'],
                DB::table('news_tag')
                    ->select('news_id', DB::raw((int) $targetTag->getKey()))
                    ->where('tag_id', $sourceTag->getKey())
                    ->whereNotIn('news_id', $alreadyOnTarget),
            );

            DB::table('news_tag')->where('tag_id', $sourceTag->getKey())->delete();

            // حالا منبع خبری ندارد؛ حذف با save/delete مدل تا observer هم اجرا شود
            $sourceTag->delete();

            activity('tags')
                ->performedOn($targetTag)
                ->causedBy($actor)
                ->event('merged')
                ->withProperties([
                    'source_id' => $sourceTag->getKey(),
                    'source_name' => $sourceTag->getTranslations('name'),
                    'target_id' => $targetTag->getKey(),
                    'moved_news' => $moved,
                ])
                ->log('ادغام برچسب «'.$sourceTag->getTranslation('name', 'fa').'» در «'.$targetTag->getTranslation('name', 'fa').'»');

            return $moved;
        });

        $this->cache->forgetTags();

        return $moved;
    }
}
