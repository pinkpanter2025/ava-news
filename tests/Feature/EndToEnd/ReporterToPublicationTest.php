<?php

namespace Tests\Feature\EndToEnd;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Filament\Resources\PendingNews\Pages\ListPendingNews;
use App\Models\Category;
use App\Models\News;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/**
 * گردش کامل خبر: خبرنگار می‌نویسد و برای بررسی می‌فرستد ← دبیر در صف تأیید منتشر می‌کند ← خبر در سایت، نقشه و فید دیده می‌شود.
 * در هر مرحله دسترسی نقش هم بررسی می‌شود (خبرنگار انتشار ندارد).
 */
class ReporterToPublicationTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    public function test_news_goes_from_reporter_draft_to_the_public_site(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $category = Category::query()->publiclyVisible()->firstOrFail();

        // ۱) خبرنگار خبر را با تصویر می‌نویسد؛ خبر تازه همیشه پیش‌نویس است
        $this->actingAs($reporter, 'admin');
        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'title' => ['fa' => 'گزارش آزمایشی گردش کامل خبر', 'en' => null],
                'body' => ['fa' => '<p>متن کامل گزارش آزمایشی که از خبرنگار تا انتشار می‌رود.</p>', 'en' => null],
                'featured_image' => UploadedFile::fake()->image('photo.jpg', 1600, 900),
                'featured_alt' => ['fa' => 'تصویر گزارش', 'en' => null],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->latest('id')->firstOrFail();
        $this->assertSame(NewsStatus::Draft, $news->status);
        $this->assertSame($reporter->id, $news->author_id);
        // پیش‌نویس هنوز در سایت نیست
        $this->get($news->publicPath())->assertNotFound();

        // ۲) خبرنگار اجازه‌ی انتشار ندارد، فقط ارسال برای بررسی
        Livewire::test(ListNews::class)
            ->assertTableActionHidden('publish', $news)
            ->callTableAction('submit', $news)
            ->assertNotified('خبر برای بررسی ارسال شد');
        $this->assertSame(NewsStatus::Pending, $news->fresh()->status);

        // ۳) دبیر خبر را در صف تأیید می‌بیند و منتشر می‌کند
        $this->actingAs($editor, 'admin');
        Livewire::test(ListPendingNews::class)
            ->assertCanSeeTableRecords([$news])
            ->callTableAction('publish', $news)
            ->assertNotified('خبر منتشر شد');
        $news->refresh();
        $this->assertSame(NewsStatus::Published, $news->status);
        $this->assertNotNull($news->published_at);
        Livewire::test(ListPendingNews::class)->assertCanNotSeeTableRecords([$news]);

        // ۴) خبر در سایت، صفحه‌ی دسته، نقشه‌ی سایت و فید دیده می‌شود
        $this->get($news->publicPath())->assertOk()->assertSee('گزارش آزمایشی گردش کامل خبر');
        $this->get('/category/'.rawurlencode((string) $category->getTranslation('slug', 'fa')))->assertOk()
            ->assertInertia(fn ($page) => $page->where('items.0.title', 'گزارش آزمایشی گردش کامل خبر'));
        $this->get('/sitemap-news-1.xml')->assertOk()->assertSee(url($news->publicPath()), false);
        $this->get('/sitemap-google-news.xml')->assertOk()->assertSee('گزارش آزمایشی گردش کامل خبر');
        $this->get('/rss.xml')->assertOk()->assertSee('گزارش آزمایشی گردش کامل خبر');

        // ۵) هر مرحله در لاگ فعالیت با انجام‌دهنده‌اش ثبت شده است
        $this->assertDatabaseHas('activity_log', ['subject_type' => $news->getMorphClass(), 'subject_id' => $news->id, 'causer_id' => $reporter->id]);
        $this->assertDatabaseHas('activity_log', ['subject_type' => $news->getMorphClass(), 'subject_id' => $news->id, 'causer_id' => $editor->id]);
    }
}
