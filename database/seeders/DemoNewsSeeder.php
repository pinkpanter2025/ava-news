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
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * داده‌ی نمونه برای دیدن ظاهر سایت عمومی در توسعه: خبر (تا ۲۰ خبر)، بازدید و تبلیغ آزمایشی.
 *
 * فقط دستی اجرا می‌شود (php artisan db:seed --class=DemoNewsSeeder) و در DatabaseSeeder نیست.
 * چرا محافظ‌ها: روی سرور اصلی و دیتابیس تست هرگز نباید داده‌ی ساختگی بسازد؛ اجرای دوباره هم چیزی اضافه نمی‌کند.
 * پاک کردن: php artisan db:seed --class=DemoCleanupSeeder
 */
class DemoNewsSeeder extends Seeder
{
    /** نامک‌های نمونه با این پیشوند ساخته می‌شوند تا اجرای دوباره قابل تشخیص باشد */
    public const SLUG_PREFIX = 'نمونه-';

    /** تا این تعداد خبر منتشرشده در دیتابیس نگه داشته می‌شود */
    private const TARGET_NEWS = 20;

    public function __construct(private readonly ImageProcessor $images) {}

    public function run(): void
    {
        if (! self::isAllowed()) {
            $this->command?->error('ساخت داده‌ی نمونه فقط در دیتابیس توسعه مجاز است.');

            return;
        }

        $this->seedPrices();
        $this->seedNews();
        $this->seedSections();
        $this->call([DemoVisitsSeeder::class, DemoAdsSeeder::class, DemoRssFeedsSeeder::class]);

        // خروجی صفحه اصلی و داشبورد کش دارد؛ بدون پاک کردن، داده‌ی تازه دیده نمی‌شود
        Cache::flush();
    }

    /** هرگز روی production و روی دیتابیس تست (جز اجرای خود تست‌ها) */
    public static function isAllowed(): bool
    {
        if (app()->isProduction()) {
            return false;
        }

        $database = (string) config('database.connections.'.config('database.default').'.database');

        return app()->runningUnitTests() || ! str_contains($database, 'testing');
    }

    /** خبرهای منتشرشده را تا ۲۰ عدد می‌رساند (اگر از قبل ۲۰ تا هست، چیزی نمی‌سازد) */
    private function seedNews(): void
    {
        $missing = self::TARGET_NEWS - News::query()->published()->count();
        if ($missing <= 0) {
            $this->command?->info('خبر منتشرشده‌ی کافی وجود دارد.');

            return;
        }

        $author = User::query()->orderBy('id')->first();
        $categories = Category::query()->where('is_active', true)->orderBy('id')->limit(6)->get();

        if ($author === null || $categories->isEmpty()) {
            $this->command?->error('کاربر یا دسته‌ی فعال پیدا نشد؛ ابتدا seederهای اصلی را اجرا کنید.');

            return;
        }

        // شماره‌ی نامک از ادامه‌ی نمونه‌های قبلی است تا اجرای دوباره نامک تکراری نسازد
        $first = News::query()->where('slug->fa', 'like', self::SLUG_PREFIX.'%')->count() + 1;
        $samples = $this->samples();

        for ($number = $first; $number < $first + $missing; $number++) {
            [$title, $lead, $breaking, $slider, $hoursAgo] = $samples[$number - 1] ?? ['خبر نمونه '.$number, 'خبر نمونه برای آزمایش ظاهر سایت.', false, false, 30 + $number * 5];
            $index = $number - 1;
            $category = $categories[$index % $categories->count()];

            $this->createNews($number, $title, $lead, $category->id, $author->id, $hoursAgo, $slider, $breaking);
        }

        $this->command?->info('خبرهای نمونه ساخته شد.');
    }

    /**
     * خبر نمونه‌ی کامل با تصویر؛ فقط ظاهر سایت را آزمایش می‌کند.
     */
    private function createNews(int $number, string $title, string $lead, int $categoryId, int $authorId, int $hoursAgo, bool $slider = false, bool $breaking = false, string $type = 'text'): News
    {
        $news = new News([
            'title' => ['fa' => $title, 'en' => 'Sample news '.$number],
            'lead' => ['fa' => $lead, 'en' => 'Short lead of sample news '.$number.'.'],
            'body' => ['fa' => '<p>'.$lead.'</p><p>این خبر فقط برای دیدن ظاهر سایت ساخته شده و محتوای واقعی ندارد.</p>', 'en' => '<p>Demo content.</p>'],
            'slug' => ['fa' => self::SLUG_PREFIX.$number, 'en' => 'sample-news-'.$number],
            'status' => NewsStatus::Published,
            'type' => $type,
            'category_id' => $categoryId,
            'author_id' => $authorId,
            'featured_media_id' => $this->makeImage($number)->id,
            'published_at' => now()->subHours($hoursAgo),
            // فرد بودن شماره: چند خبر نسخه‌ی انگلیسی دارند
            'en_enabled' => $number % 2 === 1,
            // هر پنجمین خبر «گزیده» است
            'is_featured' => $number % 5 === 0,
        ]);
        $news->show_in_slider = $slider;
        // مهلت فوری را observer از ساعت تنظیم‌شده می‌سازد
        $news->is_breaking = $breaking;
        $news->save();

        return $news;
    }

    /**
     * بلوک «بین‌الملل» (حداقل ۶ خبر) و بخش چندرسانه‌ای (۴ ویدیو، ۲ پادکست، ۲ اینفوگرافی با تصویر کاور).
     * فایل ویدیو و صدا لازم نیست؛ خبر با نوع مناسب و تصویر کاور کافی است. هر بار فقط کسری ساخته می‌شود.
     */
    private function seedSections(): void
    {
        $author = User::query()->orderBy('id')->first();
        $international = Category::query()->where('slug->fa', 'بین-الملل')->first();
        $fallback = Category::query()->where('is_active', true)->orderBy('id')->first();

        if ($author === null || $fallback === null) {
            return;
        }

        $next = News::query()->where('slug->fa', 'like', self::SLUG_PREFIX.'%')->count() + 1;
        $hours = 6;

        $internationalTitles = [
            'نشست سران منطقه‌ای درباره‌ی امنیت انرژی آغاز شد',
            'توافق تازه‌ی دو کشور برای گسترش همکاری گمرکی',
            'رایزنی وزیران خارجه درباره‌ی بازسازی مناطق آسیب‌دیده',
            'گزارش سازمان ملل از وضعیت پناهجویان در سال جاری',
            'افزایش صادرات منطقه‌ای پس از کاهش تعرفه‌ها',
            'دیدار دیپلمات‌ها در حاشیه‌ی اجلاس سالانه‌ی بین‌المللی',
        ];
        $countInternational = $international === null ? 0 : News::query()->published()->where('category_id', $international->id)->count();
        for ($i = $countInternational; $i < count($internationalTitles); $i++) {
            $this->createNews($next++, $internationalTitles[$i], 'گزارش آزمایشی از رویدادهای بین‌المللی برای دیدن ظاهر بلوک.', ($international ?? $fallback)->id, $author->id, $hours += 7);
        }

        $media = [
            'video' => [4, 'ویدیو: ', ['گزارش تصویری از نمایشگاه صنعت', 'مصاحبه با کارشناس اقتصادی', 'لحظه‌های ورزشی هفته', 'جشنواره‌ی فیلم کوتاه']],
            'podcast' => [2, 'پادکست: ', ['گفت‌وگوی هفته با تحلیلگر', 'مرور خبرهای صبح']],
            'infographic' => [2, 'اینفوگرافیک: ', ['روند قیمت‌ها در یک سال', 'سهم دسته‌ها از بازدید سایت']],
        ];
        foreach ($media as $type => [$target, $prefix, $titles]) {
            $count = News::query()->published()->where('type', $type)->count();
            for ($i = $count; $i < $target; $i++) {
                $this->createNews($next++, $prefix.$titles[$i % count($titles)], 'نمونه‌ی چندرسانه‌ای با تصویر کاور (بدون فایل ویدیو یا صدا).', $fallback->id, $author->id, $hours += 5, type: $type);
            }
        }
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
            ['وزیر اقتصاد از طرح تازه‌ی حمایت از تولید خبر داد', 'این طرح در سه ماه آینده به صورت آزمایشی اجرا می‌شود.', false, false, 36],
            ['تیم ملی برای دیدار دوستانه به اردو فراخوانده شد', 'سرمربی فهرست نهایی بازیکنان را اعلام کرد.', false, false, 44],
            ['نمایشگاه کتاب امسال با حضور ناشران خارجی برگزار می‌شود', 'برگزارکنندگان از افزایش سی درصدی فضای نمایشگاه خبر دادند.', false, false, 52],
            ['کاهش آلودگی هوا در شهرهای بزرگ طی هفته‌ی گذشته', 'بارش‌های اخیر کیفیت هوا را به محدوده‌ی قابل قبول رساند.', false, false, 60],
            ['آغاز ثبت‌نام وام ازدواج در شعب منتخب', 'متقاضیان می‌توانند با مدارک هویتی به شعب مراجعه کنند.', false, false, 70],
            ['توافق تازه‌ی تجاری میان دو کشور همسایه امضا شد', 'تعرفه‌ی چندین کالا طبق این توافق کاهش می‌یابد.', false, false, 80],
            ['هشدار هواشناسی درباره‌ی بارش شدید در نیمه‌ی شمالی', 'مردم از سفرهای غیرضروری در این مناطق پرهیز کنند.', false, false, 90],
            ['رونمایی از فناوری تازه در حوزه‌ی انرژی خورشیدی', 'بازده پنل‌های جدید نسبت به نسل قبل بالاتر گزارش شده است.', false, false, 100],
            ['گفت‌وگو با کارشناسان درباره‌ی آینده‌ی بازار مسکن', 'پیش‌بینی‌ها از ثبات نسبی قیمت‌ها در ماه‌های آینده حکایت دارد.', false, false, 115],
            ['برگزاری مسابقات قهرمانی شنا با حضور ورزشکاران برتر', 'رکوردهای تازه‌ای در این دوره ثبت شد.', false, false, 130],
            ['انتشار گزارش سالانه‌ی بانک مرکزی درباره‌ی تورم', 'نرخ تورم نقطه‌ای نسبت به ماه قبل کاهش داشته است.', false, false, 150],
            ['افتتاح خط تازه‌ی مترو در بخش غربی شهر', 'این خط روزانه صدها هزار مسافر را جابه‌جا خواهد کرد.', false, false, 170],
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
