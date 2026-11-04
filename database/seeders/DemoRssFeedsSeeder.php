<?php

namespace Database\Seeders;

use App\Models\Category;
use App\Models\RssFeed;
use Illuminate\Database\Seeder;

/**
 * سه فید عمومی فارسی فقط برای آزمایش در توسعه (عنوان با برچسب «تست»).
 *
 * اجرای دستی: php artisan db:seed --class=DemoRssFeedsSeeder؛ در DatabaseSeeder نیست و روی production اجرا نمی‌شود.
 * خواندن واقعی این فیدها فقط متن را ذخیره می‌کند و هیچ تصویری را کپی نمی‌کند. پاک‌سازی: DemoCleanupSeeder.
 */
class DemoRssFeedsSeeder extends Seeder
{
    public const TITLE_PREFIX = '[تست] ';

    /** @var array<string, string> عنوان ← آدرس فید */
    private const FEEDS = [
        'ایسنا' => 'https://www.isna.ir/rss',
        'مهر' => 'https://www.mehrnews.com/rss',
        'خبرآنلاین' => 'https://www.khabaronline.ir/rss',
    ];

    public function run(): void
    {
        if (! DemoNewsSeeder::isAllowed()) {
            return;
        }

        $category = Category::query()->where('is_active', true)->orderBy('id')->first();
        if ($category === null) {
            $this->command?->error('دسته‌ی فعال پیدا نشد؛ ابتدا seederهای اصلی را اجرا کنید.');

            return;
        }

        foreach (self::FEEDS as $title => $url) {
            RssFeed::firstOrCreate(
                ['url' => $url],
                ['title' => self::TITLE_PREFIX.$title, 'default_category_id' => $category->id, 'fetch_interval_minutes' => 30, 'is_active' => true],
            );
        }

        $this->command?->info('فیدهای آزمایشی ساخته شد.');
    }
}
