<?php

namespace App\Services\News\Import;

use App\Enums\NewsImportStatus;
use App\Jobs\ImportNewsJob;
use App\Models\NewsImport;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * شروع ایمپورت اکسل اخبار (دبیر به بالا) و اجرای آن در صف.
 *
 * چرا بررسی اولیه همان لحظه آپلود: فایل خراب، سربرگ ناقص یا بیش از ۵۰۰ ردیف باید فوراً به دبیر خبر داده شود،
 * نه بعد از رفتن به صف. خود ردیف‌ها در صف پردازش می‌شوند و گزارش خطا در news_imports می‌ماند.
 * فایل آپلودی (حتی بعد از پردازش) پاک نمی‌شود؛ قانون حفظ فایل‌های storage.
 */
class NewsImportService
{
    /** دیسک خصوصی؛ فایل ایمپورت هرگز عمومی نیست */
    public const DISK = 'local';

    /** پوشه‌ی فایل‌های ایمپورت روی دیسک خصوصی (مسیر ورودی فقط از همین پوشه پذیرفته می‌شود) */
    public const DIRECTORY = 'imports/news';

    /** سقف حجم فایل (کیلوبایت) */
    public const MAX_KILOBYTES = 5120;

    public function __construct(
        private readonly NewsImportReader $reader,
        private readonly NewsRowImporter $rowImporter,
        private readonly ContentSanitizer $sanitizer,
    ) {}

    /**
     * ثبت ایمپورت و قرار دادن در صف.
     *
     * @param  string  $relativePath  مسیر فایل روی دیسک خصوصی (از آپلود Filament)
     *
     * @throws AdminActionException
     */
    public function start(string $relativePath, string $originalName, User $actor): NewsImport
    {
        if (! Gate::forUser($actor)->allows('create', NewsImport::class)) {
            throw new AdminActionException('شما اجازه ایمپورت اخبار را ندارید.');
        }

        $path = $this->safePath($relativePath);
        $total = $this->preflight($path);

        $import = NewsImport::create([
            'user_id' => $actor->getKey(),
            'original_name' => mb_substr($this->sanitizer->singleLineText($originalName), 0, 255) ?: 'import.xlsx',
            'path' => $path,
            'status' => NewsImportStatus::Queued,
            'total_rows' => $total,
        ]);

        ImportNewsJob::dispatch($import->getKey());

        activity('news')
            ->performedOn($import)
            ->causedBy($actor)
            ->event('import_started')
            ->withProperties(['rows' => $total])
            ->log('شروع ایمپورت اکسل اخبار');

        return $import;
    }

    /**
     * پردازش ردیف‌های ایمپورت (در صف). هر ردیف جدا؛ ردیف سالم وارد می‌شود و ردیف خطادار با شماره و دلیل گزارش می‌شود.
     */
    public function process(NewsImport $import): void
    {
        $actor = $import->user_id === null ? null : User::query()->find($import->user_id);

        $import->forceFill(['status' => NewsImportStatus::Processing, 'started_at' => now()])->save();

        try {
            if (! $actor instanceof User || ! $actor->is_active || ! NewsPolicy::managesAll($actor)) {
                throw new ImportFileException('آپلودکننده دیگر اجازه ایمپورت اخبار را ندارد.');
            }

            $rows = $this->reader->read(Storage::disk(self::DISK)->path($import->path));
        } catch (ImportFileException $exception) {
            $this->fail($import, $exception->getMessage());

            return;
        }

        $imported = 0;
        $errors = [];

        foreach ($rows as $item) {
            try {
                $this->rowImporter->import($item['values'], $actor, (int) $import->getKey());
                $imported++;
            } catch (RowImportException $exception) {
                if (count($errors) < NewsImport::MAX_STORED_ERRORS) {
                    $errors[] = ['row' => $item['row'], 'message' => $exception->getMessage()];
                }
            }
        }

        $import->forceFill([
            'status' => NewsImportStatus::Completed,
            'total_rows' => count($rows),
            'imported_rows' => $imported,
            'failed_rows' => count($rows) - $imported,
            'errors' => $errors === [] ? null : $errors,
            'finished_at' => now(),
        ])->save();

        activity('news')
            ->performedOn($import)
            ->causedBy($actor)
            ->event('imported')
            ->withProperties(['imported' => $imported, 'failed' => count($rows) - $imported])
            ->log('پایان ایمپورت اکسل اخبار');
    }

    /** خطای کلی (فایل خراب یا غیرمجاز) را ثبت می‌کند؛ ردیفی وارد نشده است */
    public function fail(NewsImport $import, string $message): void
    {
        $import->forceFill([
            'status' => NewsImportStatus::Failed,
            'error_message' => mb_substr($message, 0, 1000),
            'finished_at' => now(),
        ])->save();
    }

    /**
     * مسیر فایل باید دقیقاً داخل پوشه‌ی ایمپورت باشد: مسیر از مرورگر می‌آید و نباید فایل دیگری خوانده شود.
     *
     * @throws AdminActionException
     */
    private function safePath(string $relativePath): string
    {
        $isInside = str_starts_with($relativePath, self::DIRECTORY.'/')
            && ! str_contains($relativePath, '..')
            && ! str_contains($relativePath, '\\')
            && basename($relativePath) === substr($relativePath, strlen(self::DIRECTORY) + 1);

        if (! $isInside || ! Storage::disk(self::DISK)->exists($relativePath)) {
            throw new AdminActionException('فایل آپلودشده پیدا نشد؛ دوباره آپلود کنید.');
        }

        return $relativePath;
    }

    /**
     * بررسی سریع فایل پیش از صف: حجم، امضای ZIP (xlsx یک ZIP است)، سربرگ و سقف ردیف.
     *
     * @throws AdminActionException
     */
    private function preflight(string $path): int
    {
        $disk = Storage::disk(self::DISK);

        if ($disk->size($path) > self::MAX_KILOBYTES * 1024) {
            throw new AdminActionException('حجم فایل بیش از '.(self::MAX_KILOBYTES / 1024).' مگابایت است.');
        }

        $stream = $disk->readStream($path);
        $signature = is_resource($stream) ? (string) fread($stream, 4) : '';
        if (is_resource($stream)) {
            fclose($stream);
        }
        if ($signature !== "PK\x03\x04") {
            throw new AdminActionException('فقط فایل اکسل با پسوند xlsx پذیرفته می‌شود.');
        }

        try {
            return count($this->reader->read($disk->path($path)));
        } catch (ImportFileException $exception) {
            throw new AdminActionException($exception->getMessage());
        } catch (Throwable) {
            throw new AdminActionException('فایل اکسل خوانده نشد.');
        }
    }
}
