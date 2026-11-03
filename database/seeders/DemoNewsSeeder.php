<?php

namespace Database\Seeders;

use App\Enums\NewsStatus;
use App\Enums\PriceRecordSource;
use App\Models\Category;
use App\Models\Media;
use App\Models\News;
use App\Models\PriceHistory;
use App\Models\PriceItem;
use App\Models\User;
use App\Services\Media\ImageProcessor;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * خبرهای نمونه برای دیدن ظاهر سایت عمومی در توسعه.
 *
 * فقط دستی اجرا می‌شود (php artisan db:seed --class=DemoNewsSeeder) و در DatabaseSeeder نیست.
 * چرا محافظ‌ها: روی سرور اصلی و دیتابیس تست هرگز نباید خبر ساختگی بسازد؛ اجرای دوباره هم چیزی اضافه نمی‌کند.
 */
class DemoNewsSeeder extends Seeder
{
    /** نامک‌های نمونه با این پیشوند ساخته می‌شوند تا اجرای دوباره قابل تشخیص باشد */
    private const SLUG_PREFIX = 'نمونه-';

    public function __construct(private readonly ImageProcessor $images) {}

    public function run(): void
    {
        if (app()->isProduction() || str_contains((string) config('database.connections.'.config('database.default').'.database'), 'testing')) {
            $this->command?->error('ساخت خبر نمونه فقط در دیتابیس توسعه مجاز است.');

            return;
        }

        $this->seedPrices();

        if (News::query()->where('slug->fa', self::SLUG_PREFIX.'1')->exists()) {
            $this->command?->info('خبرهای نمونه از قبل وجود دارند.');

            return;
        }

        $author = User::query()->orderBy('id')->first();
        $categories = Category::query()->where('is_active', true)->orderBy('id')->limit(6)->get();

        if ($author === null || $categories->isEmpty()) {
            $this->command?->error('کاربر یا دسته‌ی فعال پیدا نشد؛ ابتدا seederهای اصلی را اجرا کنید.');

            return;
        }

        foreach ($this->samples() as $index => [$title, $lead, $breaking, $slider, $hoursAgo]) {
            $number = $index + 1;
            $category = $categories[$index % $categories->count()];

            $news = new News([
                'title' => ['fa' => $title, 'en' => 'Sample news '.$number],
                'lead' => ['fa' => $lead, 'en' => 'Short lead of sample news '.$number.'.'],
                'body' => ['fa' => '<p>'.$lead.'</p><p>این خبر فقط برای دیدن ظاهر سایت ساخته شده و محتوای واقعی ندارد.</p>', 'en' => '<p>Demo content.</p>'],
                'slug' => ['fa' => self::SLUG_PREFIX.$number, 'en' => 'sample-news-'.$number],
                'status' => NewsStatus::Published,
                'category_id' => $category->id,
                'author_id' => $author->id,
                'featured_media_id' => $this->makeImage($number)->id,
                'published_at' => now()->subHours($hoursAgo),
                'en_enabled' => $number % 2 === 1,
            ]);
            $news->show_in_slider = $slider;
            // مهلت فوری را observer از ساعت تنظیم‌شده می‌سازد
            $news->is_breaking = $breaking;
            $news->save();
        }

        $this->command?->info('خبرهای نمونه ساخته شد.');
    }

    /** قیمت نمونه برای اقلام نوار قیمت که هنوز هیچ قیمتی ندارند (قیمت واقعی را دبیر از پنل ثبت می‌کند) */
    private function seedPrices(): void
    {
        $changes = [0.8, -0.3, 1.2, -0.1, 0.4];

        foreach (PriceItem::query()->where('show_in_ticker', true)->orderBy('sort_order')->get() as $index => $item) {
            if (PriceHistory::query()->where('price_item_id', $item->id)->exists()) {
                continue;
            }

            PriceHistory::create([
                'price_item_id' => $item->id,
                'price' => (string) (68450 + $index * 7000),
                'change_percent' => (string) $changes[$index % count($changes)],
                'source' => PriceRecordSource::Manual,
                'recorded_at' => now(),
            ]);
        }
    }

    /**
     * @return list<array{0: string, 1: string, 2: bool, 3: bool, 4: int}> [تیتر، لید، فوری، اسلایدر، چند ساعت پیش]
     */
    private function samples(): array
    {
        return [
            ['بیانیه پایانی نشست امروز منتشر شد', 'متن کامل بیانیه‌ی پایانی با حضور نمایندگان کشورها منتشر شد.', true, true, 1],
            ['جلسه فوق‌العاده مجلس فردا برگزار می‌شود', 'دستور کار جلسه شامل بررسی دو طرح مهم اقتصادی است.', true, true, 2],
            ['نرخ ارز در بازار آزاد با افزایش همراه شد', 'در معاملات امروز قیمت دلار نسبت به دیروز رشد کرد.', false, true, 3],
            ['شاخص بورس به مرز یک میلیون و چهارصد هزار واحد رسید', 'کارشناسان از ادامه‌ی روند صعودی در هفته‌ی آینده خبر می‌دهند.', false, true, 5],
            ['رایزنی دیپلمات‌ها برای کاهش تنش در منطقه ادامه دارد', 'دور تازه‌ی مذاکرات هفته‌ی آینده در یک کشور میانجی برگزار می‌شود.', false, false, 8],
            ['گزارش تازه از وضعیت تولید انرژی در سه ماهه‌ی اخیر', 'تولید در بخش‌های مختلف نسبت به مدت مشابه سال قبل بهبود یافته است.', false, false, 12],
            ['نشست خبری سخنگوی دولت درباره‌ی برنامه‌های هفته', 'سخنگو به پرسش‌های خبرنگاران درباره‌ی بودجه و یارانه‌ها پاسخ داد.', false, false, 20],
            ['بررسی روندهای بازار انرژی جهان در سال جاری', 'تحلیلگران تغییرات قیمت نفت را عامل اصلی نوسان‌ها می‌دانند.', false, false, 30],
        ];
    }

    /** تصویر ۱۶:۹ با شیب رنگ (متفاوت برای هر شماره) که از مسیر معمولی ImageProcessor عبور می‌کند */
    private function makeImage(int $number): Media
    {
        $width = 1280;
        $height = 720;
        $canvas = imagecreatetruecolor($width, $height);
        $palette = [[19, 33, 63], [29, 52, 97], [180, 80, 12], [26, 127, 75], [90, 97, 120]];
        [$r, $g, $b] = $palette[$number % count($palette)];

        // دو نوار رنگی ساده (رنگ اصلی و نارنجی برند) کافی است؛ هدف فقط داشتن تصویر واقعی برای آزمایش ظاهر است
        $main = imagecolorallocate($canvas, $r, $g, $b);
        $accent = imagecolorallocate($canvas, 242, 116, 32);

        if ($main === false || $accent === false) {
            throw new RuntimeException('ساخت تصویر نمونه ممکن نشد.');
        }

        imagefilledrectangle($canvas, 0, 0, $width, $height, $main);
        imagefilledrectangle($canvas, 0, (int) ($height * 0.88), $width, $height, $accent);

        $path = tempnam(sys_get_temp_dir(), 'ava-demo-').'.png';
        imagepng($canvas, $path);

        try {
            return $this->images->process($path);
        } finally {
            @unlink($path);
        }
    }
}
