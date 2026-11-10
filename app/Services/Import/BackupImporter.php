<?php

namespace App\Services\Import;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\Media;
use App\Models\News;
use App\Models\Page;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\PageCache;
use App\Services\Cache\SiteCache;
use App\Services\Categories\CategoryService;
use App\Services\Content\ContentSanitizer;
use App\Services\Media\EditorImageStorage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Services\News\NewsFormData;
use App\Services\News\RevisionRecorder;
use App\Services\News\TagService;
use App\Services\Pages\PageService;
use App\Services\Redirects\RedirectService;
use App\Support\Slug;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Spatie\Activitylog\Support\ActivityLogStatus;
use Throwable;

/**
 * ورود داده از بکاپ sqlite (دستور ava:import-sqlite): دسته‌ها ← خبرها (با برچسب، نویسنده، تصویر، ریدایرکت) ← نظرها ← صفحه‌های ثابت.
 *
 * اصل‌ها:
 * - فقط محتوا منتقل می‌شود (نه هویت و تنظیمات سایت قدیمی)، و هیچ رمز، ایمیل یا IP وارد نمی‌شود.
 * - هر ذخیره از مسیر مدل/سرویس سایت می‌گذرد: پاک‌سازی HTML، نسخه‌ی تاریخچه، زمان مطالعه، امتیاز سئو و کش خودکار است.
 * - اجرای دوباره چیزی را تکرار نمی‌کند (جدول import_map)؛ --dry-run هیچ‌چیز نمی‌نویسد.
 * - تصویر فقط از فایل در دسترس (پوشه‌ی uploads یا data:) وارد رسانه می‌شود؛ هرگز از اینترنت دانلود نمی‌شود.
 */
class BackupImporter
{
    public const DEFAULT_REASON_DONE = 'قبلاً وارد شده';

    private const FALLBACK_CATEGORY_KEY = '__fallback__';

    private const FALLBACK_CATEGORY_NAME = 'بدون دسته (واردشده از بکاپ)';

    private const MAX_INLINE_IMAGE_BYTES = 8 * 1024 * 1024;

    private SqliteBackupSource $source;

    private ImportOptions $options;

    private ImportReport $report;

    private ?ImportBatch $batch = null;

    private ?Closure $progress = null;

    /** @var array<string, array<string, array{id: int, created: bool}>> */
    private array $map = [];

    /** @var array<string, int> شناسه‌ی دسته‌ی منبع ← شناسه‌ی دسته‌ی مقصد (در dry-run عدد منفی نمادین) */
    private array $categoryTargets = [];

    /** @var array<string, int> کلید یکسان‌شده‌ی نام برچسب ← شناسه */
    private array $tagIndex = [];

    /** @var array<string, string> شناسه‌ی کاربر منبع ← نام */
    private array $sourceUserNames = [];

    /** @var array<string, bool> خبرهایی که در dry-run «وارد می‌شدند» (برای تشخیص نظرهایشان) */
    private array $plannedNews = [];

    /** @var array<string, bool> برچسب‌هایی که در این اجرا دیده شد (برای شمارش یکتا در گزارش) */
    private array $seenTags = [];

    /** @var array<string, bool> نویسنده‌هایی که در dry-run ساخته می‌شدند */
    private array $plannedAuthors = [];

    private int $placeholder = 0;

    private ?int $systemUserId = null;

    public function __construct(
        private readonly ContentSanitizer $sanitizer,
        private readonly CategoryService $categories,
        private readonly TagService $tags,
        private readonly PageService $pages,
        private readonly RedirectService $redirects,
        private readonly ImageProcessor $images,
        private readonly RevisionRecorder $revisions,
    ) {}

    /**
     * @param  Closure(string): void|null  $progress  پیام پیشرفت برای نمایش در کنسول
     */
    public function run(SqliteBackupSource $source, ImportOptions $options, ?Closure $progress = null): ImportReport
    {
        $this->source = $source;
        $this->options = $options;
        $this->report = new ImportReport;
        $this->progress = $progress;
        $this->map = [];
        $this->categoryTargets = [];
        $this->plannedNews = [];
        $this->plannedAuthors = [];
        $this->seenTags = [];
        $this->placeholder = 0;

        if (! $options->dryRun) {
            $systemId = User::query()->where('is_system', true)->where('is_active', true)->orderBy('id')->value('id');
            $this->systemUserId = $systemId === null ? null : (int) $systemId;
            if ($this->systemUserId === null) {
                throw new RuntimeException('کاربر سیستمی «تحریریه آوا نیوز» وجود ندارد؛ DatabaseSeeder را اجرا کنید.');
            }

            $this->batch = ImportBatch::query()->create([
                'file_name' => $source->name,
                'file_hash' => $source->hash,
                'status' => ImportBatch::RUNNING,
                'options' => $options->toArray(),
                'started_at' => now(),
            ]);
        }

        $this->loadState();

        // هر ذخیره‌ی خبر/کاربر/نظر در لاگ فعالیت یک ردیف می‌ساخت؛ ۳۰۰۰ ردیف «ساخت» لاگ پنل را پر می‌کند. فقط خلاصه‌ی اجرا ثبت می‌شود.
        $logging = app(ActivityLogStatus::class);
        $loggingWasDisabled = $logging->disabled();
        $logging->disable();

        try {
            // ایندکس جستجو در پایان با scout:import ساخته می‌شود، نه با هر خبر
            News::withoutSyncingToSearch(function (): void {
                $this->importCategories();
                $this->importNews();
                $this->importComments();
                $this->importPages();
            });
        } catch (Throwable $exception) {
            $this->batch?->forceFill(['status' => ImportBatch::FAILED, 'finished_at' => now(), 'report' => $this->report->toArray()])->save();

            throw $exception;
        } finally {
            if (! $loggingWasDisabled) {
                $logging->enable();
            }
        }

        if ($this->batch !== null) {
            $this->batch->forceFill(['status' => ImportBatch::COMPLETED, 'finished_at' => now(), 'report' => $this->report->toArray()])->save();

            app(SiteCache::class)->forgetAll();
            PageCache::flush();

            activity('system')->event('import_sqlite')->withProperties([
                'batch' => $this->batch->id,
                'imported' => array_map(fn (array $row): int => $row['imported'], $this->report->counts()),
            ])->log('ورود داده از بکاپ (دسته '.$this->batch->id.')');
        }

        return $this->report;
    }

    public function batchId(): ?int
    {
        return $this->batch?->id;
    }

    // ---------------------------------------------------------------- وضعیت اولیه

    private function loadState(): void
    {
        foreach (ImportMapEntry::query()->get() as $entry) {
            $this->map[$entry->entity][$entry->source_key] = ['id' => $entry->target_id, 'created' => $entry->created];
        }

        foreach (Tag::query()->get() as $tag) {
            $this->tagIndex[ImportText::key($tag->getTranslation('name', 'fa'))] ??= (int) $tag->getKey();
        }

        if ($this->source->hasTable('users')) {
            foreach ($this->source->all('SELECT id, name FROM users') as $row) {
                $this->sourceUserNames[(string) $row['id']] = ImportText::line((string) ($row['name'] ?? ''));
            }
        }
    }

    private function say(string $message): void
    {
        if ($this->progress !== null) {
            ($this->progress)($message);
        }
    }

    private function remember(string $entity, string $key, int $id, bool $created): void
    {
        $this->map[$entity][$key] = ['id' => $id, 'created' => $created];

        if ($this->batch !== null) {
            ImportMapEntry::query()->create(['batch_id' => $this->batch->id, 'entity' => $entity, 'source_key' => $key, 'target_id' => $id, 'created' => $created]);
        }
    }

    private function nextPlaceholder(): int
    {
        return -(++$this->placeholder);
    }

    // ---------------------------------------------------------------- دسته‌ها

    private function importCategories(): void
    {
        if (! $this->source->hasTable('categories')) {
            return;
        }

        $this->say('دسته‌ها...');

        $existing = [];
        foreach (Category::query()->orderBy('id')->get() as $category) {
            $existing[ImportText::key($category->getTranslation('name', 'fa'))] ??= (int) $category->getKey();
        }
        foreach ($this->map['category'] ?? [] as $key => $entry) {
            $this->categoryTargets[$key] = $entry['id'];
        }

        // والد پیش از فرزند
        $rows = $this->source->all('SELECT * FROM categories ORDER BY (parent_id IS NOT NULL), sort_order, id');
        foreach ($rows as $row) {
            $this->report->source('category');
            $key = (string) $row['id'];

            if (isset($this->map['category'][$key])) {
                $this->report->skipped('category', self::DEFAULT_REASON_DONE);

                continue;
            }

            $name = ImportText::line((string) ($row['name'] ?? ''));
            if ($name === '') {
                $this->report->rejected('category', 'نام خالی');

                continue;
            }

            $matched = $existing[ImportText::key($name)] ?? null;
            if ($matched !== null) {
                $this->categoryTargets[$key] = $matched;
                $this->report->matched('category');
                if (! $this->options->dryRun) {
                    $this->remember('category', $key, $matched, false);
                }

                continue;
            }

            $parentKey = trim((string) ($row['parent_id'] ?? ''));
            $parentId = $parentKey !== '' && ($this->categoryTargets[$parentKey] ?? 0) > 0 ? $this->categoryTargets[$parentKey] : null;

            if ($this->options->dryRun) {
                $this->categoryTargets[$key] = $this->nextPlaceholder();
                $this->report->imported('category');

                continue;
            }

            try {
                // طبق تصمیم مدیر پروژه، دسته‌ی تازه غیرفعال ساخته می‌شود تا خودش بازبینی و روشن کند
                $created = $this->categories->create(['name' => ['fa' => $name], 'parent_id' => $parentId, 'is_active' => false]);
            } catch (AdminActionException $exception) {
                $this->report->rejected('category', 'ساخت دسته ممکن نشد: '.$exception->getMessage());

                continue;
            }

            $this->categoryTargets[$key] = (int) $created->getKey();
            $existing[ImportText::key($name)] = (int) $created->getKey();
            $this->remember('category', $key, (int) $created->getKey(), true);
            $this->report->imported('category');
        }
    }

    /** دسته‌ی «بدون دسته» برای خبری که دسته‌اش خالی یا ناشناخته است؛ فقط یک بار و غیرفعال ساخته می‌شود */
    private function fallbackCategoryId(): int
    {
        if (isset($this->map['category'][self::FALLBACK_CATEGORY_KEY])) {
            return $this->map['category'][self::FALLBACK_CATEGORY_KEY]['id'];
        }

        if ($this->options->dryRun) {
            $this->map['category'][self::FALLBACK_CATEGORY_KEY] = ['id' => $this->nextPlaceholder(), 'created' => true];
            $this->report->note('دسته‌ی «بدون دسته» ساخته می‌شود');

            return $this->map['category'][self::FALLBACK_CATEGORY_KEY]['id'];
        }

        $existing = Category::query()->get()->first(fn (Category $c): bool => ImportText::key($c->getTranslation('name', 'fa')) === ImportText::key(self::FALLBACK_CATEGORY_NAME));
        if ($existing !== null) {
            $this->remember('category', self::FALLBACK_CATEGORY_KEY, (int) $existing->getKey(), false);

            return (int) $existing->getKey();
        }

        $created = $this->categories->create(['name' => ['fa' => self::FALLBACK_CATEGORY_NAME], 'is_active' => false]);
        $this->remember('category', self::FALLBACK_CATEGORY_KEY, (int) $created->getKey(), true);
        $this->report->note('دسته‌ی «بدون دسته» ساخته شد');

        return (int) $created->getKey();
    }

    /** @param array<string, mixed> $row */
    private function categoryFor(array $row): int
    {
        foreach (['subcategory', 'category'] as $column) {
            $key = trim((string) ($row[$column] ?? ''));
            if ($key !== '' && isset($this->categoryTargets[$key])) {
                return $this->categoryTargets[$key];
            }
        }

        return $this->fallbackCategoryId();
    }

    // ---------------------------------------------------------------- خبرها

    private function importNews(): void
    {
        $total = $this->source->count('articles');
        $limit = $this->options->limit !== null ? min($total, max(0, $this->options->limit)) : $total;
        $size = max(1, $this->options->batchSize);

        $this->say("خبرها ({$limit} از {$total})...");

        for ($offset = 0; $offset < $limit; $offset += $size) {
            $rows = $this->source->all('SELECT * FROM articles ORDER BY published_at, id LIMIT ? OFFSET ?', [min($size, $limit - $offset), $offset]);

            if ($this->options->dryRun) {
                foreach ($rows as $row) {
                    $this->processArticle($row);
                }
            } else {
                // هر دسته‌ی کوچک در یک تراکنش؛ خطای یک خبر فقط همان خبر را به نقطه‌ی ذخیره‌ی خودش برمی‌گرداند
                DB::transaction(function () use ($rows): void {
                    foreach ($rows as $row) {
                        // حافظه‌ی نگاشت‌ها هم باید با خود دیتابیس برگردد؛ وگرنه برچسبِ برگشت‌خورده هنوز «موجود» حساب می‌شد
                        $snapshot = [$this->tagIndex, $this->map];
                        try {
                            DB::transaction(fn () => $this->processArticle($row));
                        } catch (Throwable $exception) {
                            [$this->tagIndex, $this->map] = $snapshot;
                            report($exception);
                            // شناسه‌ی منبع (تصادفی، غیرشخصی) و نوع خطا فقط روی کنسول؛ در دیتابیس و گزارش ذخیره نمی‌شود
                            $this->say('  خطا در خبر '.(string) $row['id'].': '.class_basename($exception).' '.mb_substr($exception->getMessage(), 0, 220));
                            $this->report->rejected('news', 'خطای ذخیره ('.class_basename($exception).')');
                        }
                    }
                });
            }

            $this->say('  '.min($offset + $size, $limit).' / '.$limit);
        }
    }

    /** @param array<string, mixed> $row */
    private function processArticle(array $row): void
    {
        $this->report->source('news');
        $key = (string) $row['id'];

        if (isset($this->map['news'][$key])) {
            $this->upgradeExisting($row, $this->map['news'][$key]['id']);
            $this->report->skipped('news', self::DEFAULT_REASON_DONE);

            return;
        }

        $title = mb_substr(ImportText::line((string) ($row['title'] ?? '')), 0, 255);
        if ($title === '') {
            $this->report->rejected('news', 'تیتر خالی');

            return;
        }

        $body = ImportText::html((string) ($row['content'] ?? ''));
        if (! $this->options->dryRun) {
            $body = $this->inlineDataImages($body);
        }
        $body = $this->sanitizer->html($body);
        if ($body === '' || NewsFormData::isBlankHtml($body)) {
            $this->report->rejected('news', 'متن خالی یا فقط ناامن');

            return;
        }

        $sourceStatus = (string) ($row['status'] ?? '');
        $featured = $this->featuredMedia($row, $title);
        $status = match (true) {
            $sourceStatus === 'draft' => NewsStatus::Draft,
            $sourceStatus === 'published' && $featured['id'] !== null => NewsStatus::Published,
            default => NewsStatus::Pending,
        };
        if ($sourceStatus === 'scheduled') {
            $this->report->note('خبر زمان‌بندی‌شده‌ی بدون تاریخ آینده ← منتظر تأیید');
        }
        if ($featured['id'] === null) {
            $this->report->note('خبر بدون تصویر قابل ورود (نیاز به آپلود)');
        }

        $createdAt = ImportText::date((string) ($row['created_at'] ?? ''));
        $publishedAt = ImportText::date((string) ($row['published_at'] ?? '')) ?? $createdAt;
        $tagNames = $this->tagNames((string) ($row['tags'] ?? ''));
        $categoryId = $this->categoryFor($row);
        $authorId = $this->authorFor($row);

        if ($this->options->dryRun) {
            $this->plannedNews[$key] = true;
            $this->planTags($tagNames);
            $this->report->imported('news');

            return;
        }

        $lead = mb_substr(ImportText::line((string) ($row['excerpt'] ?? '')), 0, 600);
        $seoTitle = mb_substr(ImportText::line((string) ($row['seo_title'] ?? '')), 0, 255);
        $seoDescription = mb_substr(ImportText::line((string) ($row['seo_description'] ?? '')), 0, 500);

        $data = [
            'title' => ['fa' => $title],
            'body' => ['fa' => $body],
            'slug' => ['fa' => $this->uniqueSlug($title, $key)],
            'status' => $status,
            'type' => 'text',
            'category_id' => $categoryId,
            'author_id' => $authorId,
            'featured_media_id' => $featured['id'],
            'published_at' => $publishedAt,
            'views_count' => max(0, (int) ($row['views'] ?? 0)),
            'is_auto_generated' => false,
        ];
        if ($lead !== '') {
            $data['lead'] = ['fa' => $lead];
        }
        if ($seoTitle !== '') {
            $data['seo_title'] = ['fa' => $seoTitle];
        }
        if ($seoDescription !== '') {
            $data['seo_description'] = ['fa' => $seoDescription];
        }

        $news = News::query()->create($data);
        $newsId = (int) $news->getKey();

        // زمان‌های منبع (ساخت و ویرایش) حفظ می‌شود؛ به‌روزرسانی مستقیم تا رویدادی دوباره اجرا نشود
        $stamps = array_filter(['created_at' => $createdAt, 'updated_at' => ImportText::date((string) ($row['updated_at'] ?? '')) ?? $createdAt]);
        $extra = ((int) ($row['is_featured'] ?? 0)) === 1 ? ['is_featured' => true] : [];
        // ویرایش محتوایی منبع (برای «به‌روزرسانی: …» در صفحه‌ی خبر): فقط اگر بیش از ۱۰ دقیقه بعد از انتشار باشد
        $sourceUpdated = ImportText::date((string) ($row['updated_at'] ?? ''));
        if ($sourceStatus === 'published' && $sourceUpdated !== null && $publishedAt !== null && $sourceUpdated->gt($publishedAt->addMinutes(10))) {
            $extra['content_updated_at'] = $sourceUpdated;
        }
        if ($stamps !== [] || $extra !== []) {
            News::query()->whereKey($newsId)->toBase()->update($stamps + $extra);
        }

        $news->tags()->sync($this->resolveTags($tagNames));
        $this->revisions->syncTags($news);

        $this->remember('news', $key, $newsId, true);
        $this->createOldRedirect($row, $news, $sourceStatus);
        $this->report->imported('news');
    }

    /**
     * اجرای دوباره: خبری که قبلاً بی‌تصویر وارد شده و حالا فایل تصویرش در دسترس است، تصویر می‌گیرد؛
     * اگر منبعش منتشرشده بود و هنوز «منتظر تأیید» است منتشر می‌شود.
     *
     * @param  array<string, mixed>  $row
     */
    private function upgradeExisting(array $row, int $newsId): void
    {
        if ($this->options->dryRun) {
            return;
        }

        $news = News::query()->find($newsId);
        if ($news === null || $news->featured_media_id !== null) {
            return;
        }

        $featured = $this->featuredMedia($row, ImportText::line((string) ($row['title'] ?? '')));
        if ($featured['id'] === null) {
            return;
        }

        $news->featured_media_id = $featured['id'];
        if (($row['status'] ?? '') === 'published' && $news->status === NewsStatus::Pending) {
            $news->status = NewsStatus::Published;
        }
        $news->save();
        $this->report->note('خبر قبلی تصویر گرفت');
    }

    private function uniqueSlug(string $title, string $key): string
    {
        $base = Slug::persian($title);
        if ($base === '') {
            $base = 'khabar-'.Str::lower($key);
        }

        return Slug::unique($base, fn (string $candidate): bool => NewsFormData::slugExists('fa', $candidate));
    }

    /** @param array<string, mixed> $row */
    private function createOldRedirect(array $row, News $news, string $sourceStatus): void
    {
        $slug = trim((string) ($row['slug'] ?? ''));
        if ($sourceStatus !== 'published' || $slug === '' || ! str_contains($this->options->oldPath, '{slug}')) {
            return;
        }

        $from = str_replace('{slug}', $slug, $this->options->oldPath);
        $redirect = $this->redirects->handlePathChange($from, $news->publicPath());

        if ($redirect !== null && $redirect->wasRecentlyCreated) {
            $this->remember('redirect', (string) $row['id'], (int) $redirect->getKey(), true);
            $this->report->imported('redirect');
        }
    }

    // ---------------------------------------------------------------- نویسنده

    /** @param array<string, mixed> $row */
    private function authorFor(array $row): ?int
    {
        $sourceId = trim((string) ($row['author_id'] ?? ''));
        $name = ImportText::line((string) ($row['author'] ?? ''));
        if ($name === '' && $sourceId !== '') {
            $name = $this->sourceUserNames[$sourceId] ?? '';
        }
        if ($sourceId === '' && $name === '') {
            return $this->systemUserId;
        }

        $key = $sourceId !== '' ? 'id:'.$sourceId : 'name:'.ImportText::key($name);
        if (isset($this->map['user'][$key])) {
            return $this->map['user'][$key]['id'];
        }

        if ($this->options->dryRun) {
            if (! isset($this->plannedAuthors[$key])) {
                $this->plannedAuthors[$key] = true;
                $this->report->source('user');
                $this->report->imported('user');
            }

            return null;
        }

        $this->report->source('user');
        $hash = substr(md5($key), 0, 10);
        // کاربر غیرفعال، بدون نقش، با ایمیل ساختگی غیرقابل‌استفاده (.invalid) و رمز تصادفی بی‌ارتباط با رمز قدیمی؛ نام همان نام نمایشی منبع
        $user = User::query()->create([
            'name' => $name !== '' ? mb_substr($name, 0, 255) : 'نویسنده‌ی واردشده',
            'username' => 'imported.'.$hash,
            'email' => $hash.'@import.invalid',
            'password' => Str::random(64),
            'is_active' => false,
        ]);
        $this->remember('user', $key, (int) $user->getKey(), true);
        $this->report->imported('user');

        return (int) $user->getKey();
    }

    // ---------------------------------------------------------------- برچسب‌ها

    /** @return list<string> */
    private function tagNames(string $json): array
    {
        $decoded = json_decode($json, true);
        $names = [];
        foreach (is_array($decoded) ? $decoded : [] as $item) {
            $name = ImportText::line(is_string($item) ? $item : '');
            if ($name !== '' && ! isset($names[ImportText::key($name)])) {
                $names[ImportText::key($name)] = $name;
            }
        }

        return array_values($names);
    }

    /** @param list<string> $names */
    private function planTags(array $names): void
    {
        foreach ($names as $name) {
            $key = ImportText::key($name);
            $this->countTag($key);
            if (isset($this->tagIndex[$key])) {
                continue;
            }
            $this->tagIndex[$key] = $this->nextPlaceholder();
            $this->report->imported('tag');
        }
    }

    /** برچسب در گزارش یک بار (یکتا) شمرده می‌شود، نه به ازای هر خبر */
    private function countTag(string $key): void
    {
        if (! isset($this->seenTags[$key])) {
            $this->seenTags[$key] = true;
            $this->report->source('tag');
        }
    }

    /**
     * @param  list<string>  $names
     * @return list<int>
     */
    private function resolveTags(array $names): array
    {
        $ids = [];
        foreach ($names as $name) {
            $key = ImportText::key($name);
            $this->countTag($key);

            if (isset($this->tagIndex[$key])) {
                $ids[] = $this->tagIndex[$key];

                continue;
            }

            try {
                $tag = $this->tags->create(['name' => ['fa' => $name]]);
            } catch (AdminActionException $exception) {
                $this->report->rejected('tag', 'نام برچسب نامعتبر');

                continue;
            }

            $this->tagIndex[$key] = (int) $tag->getKey();
            $this->remember('tag', $key, (int) $tag->getKey(), true);
            $this->report->imported('tag');
            $ids[] = (int) $tag->getKey();
        }

        return array_values(array_unique($ids));
    }

    // ---------------------------------------------------------------- تصویر

    /**
     * تصویر شاخص: فقط data: یا فایل داخل پوشه‌ی uploads؛ هرگز دانلود از اینترنت.
     *
     * @param  array<string, mixed>  $row
     * @return array{id: int|null, reason: string|null}
     */
    private function featuredMedia(array $row, string $title): array
    {
        $key = (string) $row['id'];
        if (isset($this->map['media'][$key])) {
            return ['id' => $this->map['media'][$key]['id'], 'reason' => null];
        }

        $this->report->source('media');
        $image = trim((string) ($row['image'] ?? ''));
        if ($image === '') {
            return $this->noImage('بدون تصویر');
        }

        if (str_starts_with($image, 'data:image/')) {
            if ($this->options->dryRun) {
                return ['id' => $this->nextPlaceholder(), 'reason' => null];
            }
            $file = $this->decodeDataUri($image);
            if ($file === null) {
                return $this->noImage('تصویر data: نامعتبر');
            }
        } elseif (preg_match('#^https?://#i', $image) === 1) {
            return $this->noImage('تصویر بیرونی (دانلود نمی‌شود)');
        } elseif (str_starts_with($image, '/uploads/')) {
            $file = $this->uploadFile($image);
            if ($file === null) {
                return $this->noImage('فایل تصویر همراه بکاپ نیست');
            }
            if ($this->options->dryRun) {
                return ['id' => $this->nextPlaceholder(), 'reason' => null];
            }
        } else {
            return $this->noImage('مسیر تصویر نامعتبر');
        }

        try {
            $media = $this->images->process($file, $this->systemUserId);
        } catch (InvalidImageException) {
            return $this->noImage('فایل تصویر معتبر نیست');
        } finally {
            if (str_starts_with($image, 'data:') && is_file($file)) {
                @unlink($file);
            }
        }

        if ($title !== '' && ($media->getTranslation('alt', 'fa', false) === '')) {
            $media->setTranslation('alt', 'fa', mb_substr($title, 0, 255))->save();
        }
        $this->remember('media', $key, (int) $media->getKey(), true);
        $this->report->imported('media');

        return ['id' => (int) $media->getKey(), 'reason' => null];
    }

    /** @return array{id: null, reason: string} */
    private function noImage(string $reason): array
    {
        $this->report->skipped('media', $reason);

        return ['id' => null, 'reason' => $reason];
    }

    private function uploadFile(string $path): ?string
    {
        $dir = $this->options->uploadsDir;
        if ($dir === null || ($root = realpath($dir)) === false) {
            return null;
        }

        $relative = ltrim(substr($path, strlen('/uploads/')), '/');
        $file = realpath($root.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $relative));

        // خروج از پوشه‌ی uploads (../ یا لینک) ممنوع است
        return $file !== false && is_file($file) && str_starts_with($file, $root.DIRECTORY_SEPARATOR) ? $file : null;
    }

    /** data:image/...;base64,... ← فایل موقت (یا null اگر نامعتبر یا بزرگ‌تر از سقف) */
    private function decodeDataUri(string $uri): ?string
    {
        if (preg_match('#^data:image/(png|jpe?g|webp|gif);base64,#i', $uri, $match) !== 1) {
            return null;
        }

        $bytes = base64_decode(substr($uri, strlen($match[0])), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) > self::MAX_INLINE_IMAGE_BYTES) {
            return null;
        }

        $file = tempnam(sys_get_temp_dir(), 'avaimg');
        if ($file === false || file_put_contents($file, $bytes) === false) {
            return null;
        }

        return $file;
    }

    /**
     * تصویر data: داخل متن ← رسانه‌ی سایت (WebP و چند اندازه) و آدرس داخلی؛ نامعتبر یا بزرگ باقی بماند، پاک‌ساز حذفش می‌کند.
     * جست‌وجوی دستی (نه regex) چون یک تصویر data: ممکن است صدها کیلوبایت باشد.
     */
    private function inlineDataImages(string $html): string
    {
        $needle = 'src="data:image/';
        $out = '';
        $pos = 0;

        while (($start = strpos($html, $needle, $pos)) !== false) {
            $valueStart = $start + 5;
            $end = strpos($html, '"', $valueStart);
            if ($end === false) {
                break;
            }

            $out .= substr($html, $pos, $valueStart - $pos);
            $uri = substr($html, $valueStart, $end - $valueStart);
            $replacement = $uri;
            // یک تصویر با همان محتوا (اجرای دوباره یا خبر برگشت‌خورده) دوباره ساخته نمی‌شود
            $mediaKey = 'body:'.sha1($uri);
            $known = isset($this->map['media'][$mediaKey]) ? Media::query()->find($this->map['media'][$mediaKey]['id']) : null;
            $file = $known === null ? $this->decodeDataUri($uri) : null;

            if ($known !== null) {
                $replacement = Storage::disk(ImageProcessor::DISK)->url($known->pathForSize(EditorImageStorage::BODY_SIZE));
            } elseif ($file !== null) {
                try {
                    $media = $this->images->process($file, $this->systemUserId);
                    $this->remember('media', $mediaKey, (int) $media->getKey(), true);
                    $replacement = Storage::disk(ImageProcessor::DISK)->url($media->pathForSize(EditorImageStorage::BODY_SIZE));
                    $this->report->imported('body_image');
                } catch (InvalidImageException) {
                    $this->report->skipped('body_image', 'فایل تصویر معتبر نیست');
                } finally {
                    @unlink($file);
                }
            } else {
                $this->report->skipped('body_image', 'تصویر data: نامعتبر یا بزرگ');
            }

            $out .= $replacement;
            $pos = $end;
        }

        return $out.substr($html, $pos);
    }

    // ---------------------------------------------------------------- نظرها

    private function importComments(): void
    {
        if (! $this->source->hasTable('comments')) {
            return;
        }

        $this->say('نظرها...');

        // پاسخ‌ها بعد از نظر اصلی
        $rows = $this->source->all('SELECT * FROM comments ORDER BY (reply_to IS NOT NULL AND reply_to != \'\'), created_at, id');
        foreach ($rows as $row) {
            $this->report->source('comment');
            $key = (string) $row['id'];

            if (isset($this->map['comment'][$key])) {
                $this->report->skipped('comment', self::DEFAULT_REASON_DONE);

                continue;
            }

            $articleKey = (string) ($row['article_id'] ?? '');
            $newsId = $this->map['news'][$articleKey]['id'] ?? null;
            if ($newsId === null && ! ($this->options->dryRun && isset($this->plannedNews[$articleKey]))) {
                $this->report->skipped('comment', 'خبر این نظر وارد نشده است');

                continue;
            }

            $body = trim(ImportText::letters($this->sanitizer->multilineText((string) ($row['content'] ?? ''))));
            if ($body === '') {
                $this->report->rejected('comment', 'متن خالی');

                continue;
            }

            if ($this->options->dryRun || $newsId === null) {
                $this->report->imported('comment');

                continue;
            }

            $replyTo = trim((string) ($row['reply_to'] ?? ''));
            // ایمیل و IP نظردهنده عمداً وارد نمی‌شود؛ فقط نام نمایشی
            $name = mb_substr(ImportText::line((string) ($row['author'] ?? '')), 0, 100);
            $comment = Comment::query()->create([
                'news_id' => $newsId,
                'parent_id' => $replyTo !== '' ? ($this->map['comment'][$replyTo]['id'] ?? null) : null,
                'guest_name' => $name !== '' ? $name : null,
                'body' => $body,
                'status' => ((int) ($row['is_approved'] ?? 0)) === 1 ? CommentStatus::Approved : CommentStatus::Pending,
                'is_staff_reply' => false,
            ]);

            $at = ImportText::date((string) ($row['created_at'] ?? ''));
            if ($at !== null) {
                Comment::query()->whereKey($comment->getKey())->toBase()->update(['created_at' => $at, 'updated_at' => $at]);
            }

            $this->remember('comment', $key, (int) $comment->getKey(), true);
            $this->report->imported('comment');
        }
    }

    // ---------------------------------------------------------------- صفحه‌های ثابت

    private function importPages(): void
    {
        if (! $this->source->hasTable('settings')) {
            return;
        }

        $value = $this->source->all("SELECT value FROM settings WHERE key = 'staticPages'")[0]['value'] ?? null;
        $decoded = is_string($value) ? json_decode($value, true) : null;
        if (! is_array($decoded)) {
            return;
        }

        $this->say('صفحه‌های ثابت...');

        $taken = [];
        foreach (Page::query()->withTrashed()->get() as $page) {
            $taken[ImportText::key($page->getTranslation('title', 'fa'))] = true;
            $taken[ImportText::key($page->getTranslation('slug', 'fa'))] = true;
        }

        foreach ($decoded as $page) {
            if (! is_array($page)) {
                continue;
            }

            $this->report->source('page');
            $key = (string) ($page['id'] ?? '');
            $title = ImportText::line((string) ($page['title'] ?? ''));
            $body = $this->sanitizer->html(ImportText::html((string) ($page['content'] ?? '')));

            if (isset($this->map['page'][$key])) {
                $this->report->skipped('page', self::DEFAULT_REASON_DONE);

                continue;
            }
            if ($title === '' || $body === '' || NewsFormData::isBlankHtml($body)) {
                $this->report->rejected('page', 'عنوان یا متن خالی');

                continue;
            }
            // هم‌نام یا هم‌نامک با صفحه‌ی فعلی: صفحه‌ی فعلی دست‌نخورده می‌ماند
            if (isset($taken[ImportText::key($title)]) || isset($taken[ImportText::key((string) ($page['slug'] ?? ''))])) {
                $this->report->skipped('page', 'صفحه‌ای با همین عنوان یا نامک از قبل هست');

                continue;
            }

            if (! $this->options->dryRun) {
                try {
                    // غیرفعال: متن از سایت دیگر است و مدیر باید با هویت این سایت بازبینی کند
                    $created = $this->pages->create(['title' => ['fa' => $title], 'body' => ['fa' => $body], 'is_active' => false]);
                } catch (AdminActionException $exception) {
                    $this->report->rejected('page', 'ساخت صفحه ممکن نشد');

                    continue;
                }
                $this->remember('page', $key, (int) $created->getKey(), true);
            }

            $taken[ImportText::key($title)] = true;
            $this->report->imported('page');
        }
    }
}
