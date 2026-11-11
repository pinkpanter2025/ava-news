<?php

namespace App\Services\Import\OldSite;

use App\Enums\NewsStatus;
use App\Models\ImportMapEntry;
use App\Models\Media;
use App\Models\News;
use App\Models\User;
use App\Services\Content\ContentSanitizer;
use App\Services\Import\ImportText;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Services\News\NewsFormData;
use App\Support\Net\DisallowedHostException;
use App\Support\Net\SafeHttpClient;
use App\Support\Net\UrlGuard;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * دانلود عکس یک خبر واردشده از سایت قبلی خودمان (bartarnews.com) و وصل کردن آن به خبر.
 *
 * قواعد ایمنی (استثنای مصوبه‌ی «دانلود از اینترنت» فقط برای همین دامنه):
 * - فقط میزبان‌های config('ava-import.old_site.hosts') (SafeHttpClient با UrlGuard، در هر ریدایرکت هم)؛
 * - فقط jpg، png و webp واقعی (بررسی محتوا، نه پسوند) تا ۱۰ مگابایت؛ وگرنه رد می‌شود؛
 * - عکس با سیستم رسانه‌ی سایت (اصل + WebP چنداندازه) ذخیره می‌شود؛ alt = تیتر خبر؛
 * - خبرِ دارای عکس دوباره دانلود نمی‌شود (قابل ادامه بعد از قطع).
 */
class OldImageFetcher
{
    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    public const PENDING = 'pending';

    private const ALLOWED_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    /** بزرگ‌تر از این (عرض × ارتفاع) حتی برای کوچک‌کردن هم امن نیست و رد می‌شود (مصرف حافظه‌ی GD) */
    private const MAX_PIXELS = 200_000_000;

    /** هر ضلع عکس بزرگ‌تر از این، قبل از پردازش به همین اندازه کوچک می‌شود */
    private const MAX_SIDE = 4000;

    public function __construct(
        private readonly ImageProcessor $images,
        private readonly OldSiteThrottle $throttle,
        private readonly ContentSanitizer $sanitizer,
    ) {}

    /** وضعیت نهایی ثبت‌شده در meta؛ PENDING یعنی هنوز کاری نشده */
    public static function isFinished(ImportMapEntry $entry): bool
    {
        return in_array($entry->meta['status'] ?? self::PENDING, [self::DONE, self::SKIPPED, self::FAILED], true);
    }

    /**
     * @return string DONE | SKIPPED | FAILED
     *
     * @throws RetryableFetchException خطای گذرای سایت قبلی؛ کار بعداً دوباره امتحان می‌شود
     */
    public function fetch(ImportMapEntry $entry): string
    {
        if (self::isFinished($entry)) {
            return (string) $entry->meta['status'];
        }

        $meta = (array) $entry->meta;
        $news = News::query()->withTrashed()->find($entry->target_id);

        if ($news === null) {
            return $this->finish($entry, $meta, self::SKIPPED, 'news_missing');
        }
        if ($news->featured_media_id !== null) {
            return $this->finish($entry, $meta, self::SKIPPED, 'already_has_image');
        }

        $url = $this->absolute((string) ($meta['image'] ?? ''));
        if ($url === null) {
            return $this->finish($entry, $meta, self::SKIPPED, 'no_usable_image_path');
        }

        $download = $this->download($url);
        if (isset($download['error'])) {
            return $this->finish($entry, $meta, self::FAILED, $download['error']);
        }

        $mediaId = $this->store($download['body'], ImportText::line((string) $news->getTranslation('title', 'fa', false)));
        if ($mediaId === null) {
            return $this->finish($entry, $meta, self::FAILED, 'invalid_image');
        }

        $this->attach($news, $mediaId, (string) ($meta['source_status'] ?? ''));
        $meta['media_id'] = $mediaId;
        $meta['body_images_restored'] = $this->restoreBodyImages($news, $meta);

        return $this->finish($entry, $meta, self::DONE, null);
    }

    /**
     * عکس را به خبر وصل می‌کند و وضعیت اصلی منبع را برمی‌گرداند: منتشرشده‌ی قدیمی که فقط به‌خاطر نداشتن عکس
     * «منتظر تأیید» شده بود، با همان تاریخ انتشار اصلی منتشر می‌شود و «نیاز به آپلود» برداشته می‌شود.
     */
    private function attach(News $news, int $mediaId, string $sourceStatus): void
    {
        $news->featured_media_id = $mediaId;

        if ($sourceStatus === 'published' && $news->status === NewsStatus::Pending && $news->published_at !== null) {
            $news->status = NewsStatus::Published;
        }

        $news->save();
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private function mark(array $meta, string $status, ?string $reason): array
    {
        $meta['status'] = $status;
        $meta['reason'] = $reason;
        $meta['finished_at'] = now()->toIso8601String();

        return $meta;
    }

    /** @param array<string, mixed> $meta */
    private function finish(ImportMapEntry $entry, array $meta, string $status, ?string $reason): string
    {
        $entry->meta = $this->mark($meta, $status, $reason);
        $entry->save();

        return $status;
    }

    /** آدرس مطلق مجاز یا null (دامنه‌ی دیگر، data:، مسیر نامعتبر) */
    public function absolute(string $path): ?string
    {
        $path = trim($path);
        if ($path === '') {
            return null;
        }

        if (preg_match('#^https?://#i', $path) === 1) {
            $host = strtolower((string) parse_url($path, PHP_URL_HOST));

            return in_array($host, (array) config('ava-import.old_site.hosts'), true) ? $path : null;
        }

        return str_starts_with($path, '/') && ! str_starts_with($path, '//') && ! str_contains($path, '..')
            ? rtrim((string) config('ava-import.old_site.origin'), '/').$path
            : null;
    }

    /**
     * @return array{body: string}|array{error: string}
     *
     * @throws RetryableFetchException
     */
    private function download(string $url): array
    {
        $this->throttle->wait();
        UrlGuard::resolveUsing(fn (string $host): array => $this->throttle->resolve($host));

        try {
            $response = SafeHttpClient::get($url, [
                'max_bytes' => (int) config('ava-import.old_site.max_bytes'),
                'user_agent' => (string) config('ava-import.old_site.user_agent'),
                'accept' => 'image/jpeg,image/png,image/webp;q=0.9,*/*;q=0.1',
                'allowed_hosts' => array_values((array) config('ava-import.old_site.hosts')),
                'timeout' => 30,
            ]);
        } catch (DisallowedHostException) {
            return ['error' => 'domain_not_allowed'];
        } catch (RuntimeException $exception) {
            if (str_contains($exception->getMessage(), 'حجم')) {
                return ['error' => 'too_large'];
            }

            // خطای DNS یا شبکه (UnsafeUrlException هم از نوع RuntimeException است): گذرا، بعداً دوباره
            throw new RetryableFetchException($exception->getMessage());
        } finally {
            UrlGuard::resolveUsing(null);
        }

        $status = $response['status'];

        if ($status === 429 || $status >= 500) {
            throw new RetryableFetchException('HTTP '.$status);
        }
        if ($status === 404 || $status === 410) {
            return ['error' => 'not_found'];
        }
        if ($status !== 200) {
            return ['error' => 'http_'.$status];
        }

        return ['body' => $response['body']];
    }

    /** نوع واقعی (با محتوا) و حجم سنجیده و با سیستم رسانه ذخیره می‌شود؛ null اگر مجاز یا معتبر نبود */
    private function store(string $body, string $alt): ?int
    {
        if ($body === '' || strlen($body) > (int) config('ava-import.old_site.max_bytes')) {
            return null;
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($body);
        if (! in_array($mime, self::ALLOWED_MIMES, true)) {
            return null;
        }

        // عکس ده‌ها مگاپیکسلی (حتی با حجم فایل کم) هنگام تبدیل حافظه‌ی PHP را می‌خورد و worker را با خطای کشنده می‌انداخت
        $size = @getimagesizefromstring($body);
        if ($size === false || $size[0] * $size[1] > self::MAX_PIXELS) {
            return null;
        }

        $previousLimit = ini_get('memory_limit');
        // کوچک‌کردن و تبدیل چند اندازه‌ی WebP از یک عکس بزرگ به حافظه‌ی بیشتری نیاز دارد؛ فقط در همین عملیات و بعد برمی‌گردد
        ini_set('memory_limit', '1024M');

        // عکس بزرگ رد نمی‌شود؛ پیش از پردازش به حداکثر ۴۰۰۰ پیکسل (در هر ضلع) کوچک می‌شود
        if (max($size[0], $size[1]) > self::MAX_SIDE) {
            $body = $this->shrink($body, $size[0], $size[1], (string) $mime);
            if ($body === null) {
                ini_set('memory_limit', (string) $previousLimit);

                return null;
            }
        }

        $tmp = tempnam(sys_get_temp_dir(), 'avaold');
        if ($tmp === false || file_put_contents($tmp, $body) === false) {
            ini_set('memory_limit', (string) $previousLimit);

            return null;
        }

        try {
            $media = $this->images->process($tmp, $this->systemUserId(), (int) config('ava-import.old_site.max_bytes'));
        } catch (InvalidImageException) {
            return null;
        } finally {
            ini_set('memory_limit', (string) $previousLimit);
            @unlink($tmp);
        }

        if ($alt !== '') {
            $media->setTranslation('alt', 'fa', mb_substr($alt, 0, 255))->save();
        }

        return (int) $media->getKey();
    }

    /** عکس را با حفظ نسبت به حداکثر MAX_SIDE پیکسل در هر ضلع کوچک می‌کند؛ null اگر خواندن یا نوشتن نشد */
    private function shrink(string $body, int $width, int $height, string $mime): ?string
    {
        $source = @imagecreatefromstring($body);
        if ($source === false) {
            return null;
        }

        $ratio = self::MAX_SIDE / max($width, $height);
        $scaled = imagescale($source, max(1, (int) round($width * $ratio)), max(1, (int) round($height * $ratio)), IMG_BICUBIC);
        unset($source);
        if ($scaled === false) {
            return null;
        }

        ob_start();
        $written = match ($mime) {
            'image/png' => imagepng($scaled, null, 6),
            'image/webp' => imagewebp($scaled, null, 90),
            default => imagejpeg($scaled, null, 90),
        };
        $output = (string) ob_get_clean();
        unset($scaled);

        return $written && $output !== '' ? $output : null;
    }

    private function systemUserId(): ?int
    {
        $id = User::query()->where('is_system', true)->orderBy('id')->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * عکس‌های داخل متن که از دامنه‌ی خودمان بودند (در برنامه‌ریزی از منبع خوانده شده): دانلود و در جای خودشان در متن گذاشته می‌شوند.
     * عکس دامنه‌های دیگر هرگز؛ پاک‌ساز سایت همچنان آن‌ها را حذف می‌کند. خطای یک عکس بقیه را متوقف نمی‌کند.
     *
     * @param  array<string, mixed>  $meta
     */
    private function restoreBodyImages(News $news, array $meta): int
    {
        $sources = array_values(array_filter((array) ($meta['body_images'] ?? []), 'is_string'));
        $content = (string) ($meta['content'] ?? '');
        if ($sources === [] || $content === '') {
            return 0;
        }

        $replacements = [];
        foreach (array_unique($sources) as $src) {
            $url = $this->absolute($src);
            if ($url === null) {
                continue;
            }

            try {
                $download = $this->download($url);
            } catch (RetryableFetchException) {
                continue;
            }

            $mediaId = isset($download['body']) ? $this->store($download['body'], '') : null;
            if ($mediaId !== null) {
                $media = Media::query()->find($mediaId);
                $media !== null && $replacements[$src] = Storage::disk(ImageProcessor::DISK)->url($media->pathForSize('medium'));
            }
        }

        if ($replacements === []) {
            return 0;
        }

        $html = ImportText::html($content);
        foreach ($replacements as $original => $local) {
            $html = str_replace('src="'.$original.'"', 'src="'.$local.'"', $html);
        }
        $html = $this->sanitizer->html($html);

        if ($html !== '' && ! NewsFormData::isBlankHtml($html)) {
            $news->setTranslation('body', 'fa', $html)->save();
        }

        return count($replacements);
    }
}
