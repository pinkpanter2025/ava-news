<?php

namespace Database\Seeders;

use App\Enums\AdSlotType;
use App\Models\AdSlot;
use App\Models\AiJob;
use App\Models\Media;
use App\Models\News;
use App\Models\PageVisit;
use App\Models\RssFeed;
use App\Models\RssItem;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * پاک کردن داده‌ی نمونه (php artisan db:seed --class=DemoCleanupSeeder).
 *
 * فقط چیزهایی پاک می‌شوند که با نشانه‌ی نمونه ساخته شده‌اند: خبرهای با نامک «نمونه-…» و بازدید و رسانه‌ی همان‌ها،
 * بازدیدهای با هش demo-، و تبلیغ‌های آزمایشی (جایگاه به حالت غیرفعال و خالی برمی‌گردد). خبر و تبلیغ واقعی دست نمی‌خورد.
 */
class DemoCleanupSeeder extends Seeder
{
    public function run(): void
    {
        if (! DemoNewsSeeder::isAllowed()) {
            $this->command?->error('پاک‌سازی نمونه فقط در دیتابیس توسعه مجاز است.');

            return;
        }

        DB::transaction(function (): void {
            $news = News::query()->withTrashed()->where('slug->fa', 'like', DemoNewsSeeder::SLUG_PREFIX.'%')->get();
            $ids = $news->modelKeys();
            $mediaIds = $news->pluck('featured_media_id')->filter()->unique()->values()->all();

            PageVisit::query()->where('visitor_hash', 'like', DemoVisitsSeeder::HASH_PREFIX.'%')->delete();
            DB::table('visit_daily_stats')->where('visitable_type', News::class)->whereIn('visitable_id', $ids)->delete();

            // هر خبر جدا (نه حذف گروهی) تا رابطه‌ها و رویدادهای مدل اجرا شوند
            foreach ($news as $item) {
                $item->forceDelete();
            }

            foreach (Media::query()->whereIn('id', $mediaIds)->get() as $media) {
                $media->delete();
            }

            $this->resetAds();

            // خبرهای خودکار و کارهای هوش مصنوعیِ ساخته‌شده از فیدهای آزمایشی
            $demoItemIds = RssItem::query()->whereHas('feed', fn ($query) => $query->where('title', 'like', DemoRssFeedsSeeder::TITLE_PREFIX.'%'))->pluck('id')->all();
            foreach (News::query()->withTrashed()->whereIn('rss_item_id', $demoItemIds)->get() as $auto) {
                $auto->forceDelete();
            }
            AiJob::query()->whereIn('rss_item_id', $demoItemIds)->delete();

            // فیدهای آزمایشی (آیتم‌های خامشان با cascade پاک می‌شود)
            foreach (RssFeed::query()->where('title', 'like', DemoRssFeedsSeeder::TITLE_PREFIX.'%')->get() as $feed) {
                $feed->delete();
            }
        });

        Cache::flush();
        $this->command?->info('داده‌ی نمونه پاک شد.');
    }

    private function resetAds(): void
    {
        foreach (AdSlot::query()->get() as $slot) {
            $demoImage = $slot->image !== null && str_starts_with($slot->image, DemoAdsSeeder::IMAGE_DIR.'/');
            $demoCode = $slot->code !== null && str_contains($slot->code, DemoAdsSeeder::CODE_MARKER);

            if (! $demoImage && ! $demoCode) {
                continue;
            }

            if ($demoImage) {
                Storage::disk('public')->delete($slot->image);
            }

            $slot->type = AdSlotType::Image;
            $slot->image = null;
            $slot->code = null;
            $slot->url = null;
            $slot->is_active = false;
            $slot->save();
        }
    }
}
