<?php

namespace Tests\Feature\Import;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ImportBatch;
use App\Models\ImportMapEntry;
use App\Models\Media;
use App\Models\News;
use App\Models\Page;
use App\Models\Redirect;
use App\Models\Tag;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use PDO;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** ورود داده از بکاپ sqlite روی یک فایل کوچک ساخته‌شده در تست: نگاشت، پاک‌سازی، تکرارپذیری و برگرداندن */
class BackupImportTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private string $file;

    private string $uploads;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Http::fake();
        $this->file = tempnam(sys_get_temp_dir(), 'bk').'.sqlite3';
        $this->uploads = sys_get_temp_dir().DIRECTORY_SEPARATOR.'uploads-'.uniqid();
    }

    protected function tearDown(): void
    {
        @unlink($this->file);
        foreach (glob($this->uploads.'/images/*') ?: [] as $image) {
            @unlink($image);
        }
        @rmdir($this->uploads.'/images');
        @rmdir($this->uploads);

        parent::tearDown();
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(60, 40);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /** @param array<string, mixed> $overrides */
    private function article(string $id, array $overrides = []): array
    {
        return $overrides + [
            'id' => $id, 'title' => "تيتر  خبر {$id}", 'slug' => "old-slug-{$id}", 'excerpt' => 'لید  كوتاه', 'content' => '<p>متن  كامل خبر</p>',
            'image' => '', 'category' => 'politics', 'subcategory' => '', 'tags' => '["اقتصاد","  سياست  "]', 'author' => 'نويسنده یک', 'author_id' => 'u1',
            'published_at' => '2026-09-19T06:09:16.919Z', 'created_at' => '2026-09-19T05:00:00.000Z', 'updated_at' => '2026-09-20T05:00:00.000Z', 'status' => 'published',
            'scheduled_at' => null, 'is_featured' => 0, 'is_slider' => 1, 'is_breaking' => 1, 'views' => 7, 'seo_title' => 'عنوان سئو', 'seo_description' => 'توضیح سئو',
            'seo_keywords' => '', 'read_time' => 3, 'video_url' => '', 'video_type' => '', 'has_video' => 0, 'gallery' => '[]', 'show_author' => 1, 'show_view_count' => 1, 'news_source' => '',
        ];
    }

    /**
     * فایل بکاپ کوچک با همان ساختار بکاپ واقعی.
     *
     * @param  list<array<string, mixed>>  $articles
     */
    private function makeBackup(array $articles, bool $withExtras = true): void
    {
        $pdo = new PDO('sqlite:'.$this->file);
        $columns = array_keys($this->article('x'));
        $pdo->exec('CREATE TABLE articles ('.implode(', ', array_map(fn (string $c): string => '"'.$c.'" TEXT', $columns)).')');
        foreach ($articles as $row) {
            $pdo->prepare('INSERT INTO articles ('.implode(',', array_map(fn (string $c): string => '"'.$c.'"', $columns)).') VALUES ('.implode(',', array_fill(0, count($columns), '?')).')')
                ->execute(array_map(fn (string $c): mixed => $row[$c] ?? null, $columns));
        }
        $pdo->exec('CREATE TABLE categories (id TEXT, name TEXT, slug TEXT, parent_id TEXT, icon TEXT, description TEXT, is_active INTEGER, sort_order INTEGER)');
        $pdo->exec("INSERT INTO categories VALUES ('politics','سياست','x',NULL,'','',1,1),('domestic','سیاست داخلی','d','politics','','',1,1),('sport','ورزش','s',NULL,'','',0,2)");
        $pdo->exec('CREATE TABLE users (id TEXT, name TEXT, email TEXT, password_hash TEXT, role TEXT, avatar TEXT, created_at TEXT, is_active INTEGER, articles_count INTEGER)');
        $pdo->exec("INSERT INTO users VALUES ('u1','نويسنده یک','secret.person@example.com','OLD-HASH-VALUE','editor','','2026-01-01T00:00:00.000Z',1,5)");
        $pdo->exec('CREATE TABLE comments (id TEXT, article_id TEXT, author TEXT, email TEXT, content TEXT, created_at TEXT, is_approved INTEGER, reply_to TEXT)');
        $pdo->exec('CREATE TABLE settings (key TEXT, value TEXT)');

        if ($withExtras) {
            $pdo->exec("INSERT INTO comments VALUES ('c1','a1','نظر دهنده','private.mail@example.com','<b>نظر</b> مفید','2026-09-20T07:00:00.000Z',1,NULL),('c2','a1','پاسخ','','پاسخ به نظر','2026-09-20T08:00:00.000Z',0,'c1')");
            $pdo->prepare("INSERT INTO settings VALUES ('staticPages', ?), ('licenseKey', 'SECRET-LICENSE')")->execute([json_encode([
                ['id' => 'privacy', 'title' => 'حریم خصوصی', 'slug' => 'privacy', 'content' => '<p>متن</p><script>alert(1)</script>'],
                ['id' => 'about', 'title' => 'درباره ما', 'slug' => 'about', 'content' => '<p>درباره</p>'],
            ], JSON_UNESCAPED_UNICODE)]);
        }
    }

    private function runImport(array $options = []): int
    {
        return $this->artisan('ava:import-sqlite', ['path' => $this->file] + $options)->run();
    }

    public function test_dry_run_reports_but_writes_nothing(): void
    {
        $this->makeBackup([$this->article('a1'), $this->article('a2')]);
        $newsBefore = News::query()->count();
        $tagsBefore = Tag::query()->count();

        $this->artisan('ava:import-sqlite', ['path' => $this->file, '--dry-run' => true])
            ->expectsOutputToContain('dry-run')
            ->assertSuccessful();

        $this->assertSame($newsBefore, News::query()->count());
        $this->assertSame($tagsBefore, Tag::query()->count());
        $this->assertSame(0, ImportBatch::query()->count());
        $this->assertSame(0, ImportMapEntry::query()->count());
        $this->assertSame(0, User::query()->where('email', 'like', '%@import.invalid')->count());
    }

    public function test_import_maps_text_dates_status_tags_authors_comments_pages_and_redirects(): void
    {
        $existingPolitics = Category::query()->where('slug->fa', 'سیاست')->firstOrFail();
        $this->makeBackup([
            $this->article('a1', ['category' => 'politics', 'subcategory' => 'domestic', 'content' => '<p style="color:red" onclick="x()">متن  كامل</p><script>alert(1)</script><img src="https://evil.example/x.jpg"><a href="https://ok.example/path-ي">لینک</a>']),
            $this->article('a2', ['status' => 'draft', 'category' => 'sport', 'author' => '', 'author_id' => '', 'tags' => '[]', 'excerpt' => '']),
            $this->article('a3', ['category' => 'unknown-cat', 'title' => ' فقط  فاصله ']),
        ]);

        $this->assertSame(0, $this->runImport(['--old-path' => '/article/{slug}']));

        $first = News::query()->where('slug->fa', 'تیتر-خبر-a1')->firstOrFail();
        // ی/ک عربی ← فارسی و فاصله‌ی اضافه حذف
        $this->assertSame('تیتر خبر a1', $first->getTranslation('title', 'fa'));
        $this->assertSame('لید کوتاه', $first->getTranslation('lead', 'fa'));
        // HTML با پاک‌ساز سایت: اسکریپت، on*، style و تصویر بیرونی حذف؛ لینک و متن سالم
        $body = $first->getTranslation('body', 'fa');
        $this->assertStringContainsString('متن کامل', $body);
        $this->assertStringNotContainsString('script', $body);
        $this->assertStringNotContainsString('onclick', $body);
        $this->assertStringNotContainsString('style=', $body);
        $this->assertStringNotContainsString('evil.example', $body);
        $this->assertStringContainsString('href="https://ok.example/path-ي"', $body);
        // تاریخ UTC ← وقت تهران (۱۹ سپتامبر، ۰۶:۰۹ UTC = ۰۹:۳۹ تهران)
        $this->assertSame('2026-09-19 09:39:16', $first->published_at?->format('Y-m-d H:i:s'));
        $this->assertSame('2026-09-19 08:30:00', $first->created_at?->format('Y-m-d H:i:s'));
        $this->assertSame(7, $first->views_count);
        // بدون فایل تصویر ← منتظر تأیید (نیاز به آپلود)، نه منتشرشده
        $this->assertSame(NewsStatus::Pending, $first->status);
        $this->assertNull($first->featured_media_id);
        $this->assertFalse($first->is_auto_generated);
        // برچسب‌ها یکسان‌شده و بدون تکرار
        $this->assertEqualsCanonicalizing(['اقتصاد', 'سیاست'], $first->tags()->get()->map(fn (Tag $t): string => $t->getTranslation('name', 'fa'))->all());
        // دسته‌ی هم‌نام (با ی عربی) و زیردسته‌ی هم‌نام: همان موجود؛ ورزش و ناشناس: غیرفعال
        $this->assertSame(Category::query()->where('slug->fa', 'سیاست-داخلی')->value('id'), $first->category_id);
        $this->assertSame(1, Category::query()->where('slug->fa', 'سیاست')->count());
        $this->assertNotNull($existingPolitics);
        $sport = Category::query()->where('name->fa', 'ورزش')->firstOrFail();
        $this->assertFalse($sport->is_active);
        $fallback = Category::query()->where('name->fa', 'بدون دسته (واردشده از بکاپ)')->firstOrFail();
        $this->assertFalse($fallback->is_active);

        $draft = News::query()->where('title->fa', 'تیتر خبر a2')->firstOrFail();
        $this->assertSame(NewsStatus::Draft, $draft->status);
        $this->assertSame($sport->id, $draft->category_id);
        // بدون نویسنده ← کاربر سیستمی «تحریریه»
        $this->assertTrue((bool) $draft->author?->is_system);
        $this->assertSame($fallback->id, News::query()->where('title->fa', 'فقط فاصله')->firstOrFail()->category_id);

        // نویسنده‌ی منبع: غیرفعال، بدون نقش، بدون ایمیل و رمز قدیمی
        $author = $first->author;
        $this->assertInstanceOf(User::class, $author);
        $this->assertFalse($author->is_active);
        $this->assertSame([], $author->getRoleNames()->all());
        $this->assertStringEndsWith('@import.invalid', $author->email);
        $this->assertStringNotContainsString('example.com', $author->email);
        $this->assertFalse(Hash::check('OLD-HASH-VALUE', $author->password));
        $this->assertSame('نویسنده یک', $author->name);

        // نظرها: وضعیت تأیید، پاسخ، بدون ایمیل و IP
        $comments = Comment::query()->orderBy('id')->get();
        $this->assertCount(2, $comments);
        $this->assertSame(CommentStatus::Approved, $comments[0]->status);
        $this->assertSame('نظر مفید', $comments[0]->body);
        $this->assertNull($comments[0]->guest_email);
        $this->assertNull($comments[0]->ip);
        $this->assertSame(CommentStatus::Pending, $comments[1]->status);
        $this->assertSame($comments[0]->id, $comments[1]->parent_id);
        $this->assertSame($first->id, $comments[0]->news_id);

        // صفحه‌ی ثابت: هم‌نام موجود ساخته نمی‌شود؛ تازه غیرفعال و پاک‌سازی‌شده
        $privacy = Page::query()->where('title->fa', 'حریم خصوصی')->firstOrFail();
        $this->assertFalse($privacy->is_active);
        $this->assertStringNotContainsString('script', $privacy->getTranslation('body', 'fa'));

        // ریدایرکت ۳۰۱ از آدرس قدیمی منتشرشده‌ی منبع
        $redirect = Redirect::query()->where('from_path', 'like', '/article/old-slug-a1%')->firstOrFail();
        $this->assertSame(301, $redirect->status_code);
        $this->assertSame(rawurldecode($first->publicPath()), $redirect->to_path);

        // هیچ داده‌ی شخصی یا محرمانه‌ای در دیتابیس نیست
        $dump = json_encode([User::query()->pluck('email')->all(), Comment::query()->pluck('guest_email')->all(), ImportBatch::query()->pluck('report')->all()], JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('secret.person', (string) $dump);
        $this->assertStringNotContainsString('private.mail', (string) $dump);
        $this->assertStringNotContainsString('SECRET-LICENSE', (string) json_encode(DB::table('settings')->get()));

        // بازنمایی نشان «واردشده از بکاپ» و فیلتر در فهرست اخبار پنل
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListNews::class)
            ->filterTable('imported', true)
            ->assertCanSeeTableRecords([$first, $draft])
            ->assertSee('واردشده از بکاپ');
    }

    public function test_tags_that_differ_only_by_diacritics_or_zwnj_become_one_tag_and_never_break_the_import(): void
    {
        $this->makeBackup([
            $this->article('a1', ['tags' => json_encode(['تنگهٔ هرمز', 'بودجه ۱۴۰۵'], JSON_UNESCAPED_UNICODE)]),
            $this->article('a2', ['tags' => json_encode(['تنگه هرمز', "بودجه\u{200C}۱۴۰۵", 'ابَرالنینو', 'ابرالنینو'], JSON_UNESCAPED_UNICODE)]),
        ], withExtras: false);

        $this->assertSame(0, $this->runImport());

        $this->assertSame(2, News::query()->where('title->fa', 'like', 'تیتر خبر%')->count());
        // تنگه هرمز، بودجه ۱۴۰۵، ابرالنینو: سه برچسب (نه شش)
        $this->assertSame(3, Tag::query()->whereIn('id', DB::table('news_tag')->select('tag_id'))->count());
    }

    public function test_rerun_does_not_duplicate_anything(): void
    {
        $this->makeBackup([$this->article('a1'), $this->article('a2')]);

        $this->runImport();
        $counts = [News::query()->count(), Tag::query()->count(), Comment::query()->count(), Category::query()->count(), Page::query()->count(), User::query()->count(), Redirect::query()->count(), ImportMapEntry::query()->count()];

        $this->runImport();

        $this->assertSame($counts, [News::query()->count(), Tag::query()->count(), Comment::query()->count(), Category::query()->count(), Page::query()->count(), User::query()->count(), Redirect::query()->count(), ImportMapEntry::query()->count()]);
        $this->assertSame(2, ImportBatch::query()->count());
    }

    public function test_limit_imports_only_the_first_articles(): void
    {
        $this->makeBackup([$this->article('a1', ['published_at' => '2026-01-01T00:00:00.000Z']), $this->article('a2'), $this->article('a3')], withExtras: false);
        $before = News::query()->count();

        $this->runImport(['--limit' => 2]);

        $this->assertSame($before + 2, News::query()->count());
    }

    public function test_images_come_only_from_data_uri_or_uploads_folder_and_never_from_the_internet(): void
    {
        mkdir($this->uploads.'/images', 0777, true);
        file_put_contents($this->uploads.'/images/real.png', $this->png());
        $dataUri = 'data:image/png;base64,'.base64_encode($this->png());
        $this->makeBackup([
            $this->article('a1', ['image' => $dataUri]),
            $this->article('a2', ['image' => 'https://cdn.example.net/photo.jpg']),
            $this->article('a3', ['image' => '/uploads/images/missing.png']),
            $this->article('a4', ['image' => '/uploads/images/real.png']),
            $this->article('a5', ['image' => '/uploads/../../etc/passwd']),
            $this->article('a6', ['content' => '<p>متن</p><img src="data:image/png;base64,'.base64_encode($this->png()).'">']),
        ], withExtras: false);

        // بدون پوشه‌ی uploads: فقط data: وارد می‌شود
        $this->runImport();

        $byTitle = fn (string $id): News => News::query()->where('title->fa', "تیتر خبر {$id}")->firstOrFail();
        $withData = $byTitle('a1');
        $this->assertSame(NewsStatus::Published, $withData->status);
        $this->assertNotNull($withData->featured_media_id);
        $this->assertTrue(Storage::disk('public')->exists((string) Media::query()->findOrFail($withData->featured_media_id)->path));
        foreach (['a2', 'a3', 'a4', 'a5'] as $id) {
            $this->assertNull($byTitle($id)->featured_media_id, $id);
            $this->assertSame(NewsStatus::Pending, $byTitle($id)->status, $id);
        }
        // تصویر data: داخل متن وارد رسانه و آدرس داخلی شد
        $this->assertMatchesRegularExpression('#<img[^>]+src="/storage/media/#', $byTitle('a6')->getTranslation('body', 'fa'));
        Http::assertNothingSent();

        // اجرای دوباره با پوشه‌ی uploads: خبر بی‌تصویر قبلی تصویر می‌گیرد و منتشر می‌شود (مسیر خارج از پوشه هرگز)
        $this->runImport(['--uploads' => $this->uploads]);

        $this->assertNotNull($byTitle('a4')->featured_media_id);
        $this->assertSame(NewsStatus::Published, $byTitle('a4')->status);
        $this->assertNull($byTitle('a5')->featured_media_id);
        $this->assertSame(NewsStatus::Pending, $byTitle('a3')->status);
        Http::assertNothingSent();
    }

    public function test_rollback_removes_only_the_import_data_and_keeps_existing_data_and_media_files(): void
    {
        $this->makeBackup([$this->article('a1', ['image' => 'data:image/png;base64,'.base64_encode($this->png())]), $this->article('a2')]);
        $manualNews = $this->makeNews($this->makePanelUser('editor'));
        $manualTag = Tag::query()->create(['name' => ['fa' => 'اقتصاد'], 'slug' => 'eghtesad']);
        $manualNews->tags()->attach($manualTag->id);
        $before = ['news' => News::query()->count(), 'tags' => Tag::query()->count(), 'categories' => Category::query()->count(), 'pages' => Page::query()->count(), 'users' => User::query()->count()];

        $this->runImport();
        $batch = ImportBatch::query()->firstOrFail();
        $this->assertGreaterThan($before['news'], News::query()->count());
        $mediaPath = (string) Media::query()->latest('id')->firstOrFail()->path;

        // dry-run برگرداندن: چیزی پاک نمی‌شود
        $this->artisan('ava:import-rollback', ['batch' => $batch->id, '--dry-run' => true])->assertSuccessful();
        $this->assertGreaterThan($before['news'], News::query()->count());

        $this->artisan('ava:import-rollback', ['batch' => $batch->id, '--force' => true])->assertSuccessful();

        $this->assertSame($before, ['news' => News::query()->count(), 'tags' => Tag::query()->count(), 'categories' => Category::query()->count(), 'pages' => Page::query()->count(), 'users' => User::query()->count()]);
        $this->assertSame(0, Comment::query()->count());
        $this->assertSame(0, Redirect::query()->count());
        // برچسب هم‌نامِ از قبل، و خبر دستی سالم؛ فایل رسانه سر جایش
        $this->assertTrue($manualNews->fresh()?->tags()->whereKey($manualTag->id)->exists() ?? false);
        $this->assertTrue(Storage::disk('public')->exists($mediaPath));
        $this->assertSame(ImportBatch::ROLLED_BACK, $batch->fresh()?->status);

        // برگرداندن دوباره رد می‌شود و ورود تازه ممکن است
        $this->artisan('ava:import-rollback', ['batch' => $batch->id, '--force' => true])->assertFailed();
        $this->runImport();
        $this->assertGreaterThan($before['news'], News::query()->count());
    }

    public function test_bad_file_and_unknown_batch_fail_cleanly(): void
    {
        file_put_contents($this->file, 'not a sqlite file at all');
        $this->artisan('ava:import-sqlite', ['path' => $this->file])->assertFailed();
        $this->artisan('ava:import-sqlite', ['path' => $this->file.'.missing'])->assertFailed();
        $this->artisan('ava:import-rollback', ['batch' => 999])->assertFailed();
    }

    public function test_source_file_is_never_modified(): void
    {
        $this->makeBackup([$this->article('a1')]);
        $hash = hash_file('sha256', $this->file);

        $this->runImport();
        $this->runImport(['--dry-run' => true]);

        $this->assertSame($hash, hash_file('sha256', $this->file));
        $this->assertFileDoesNotExist($this->file.'-journal');
    }
}
