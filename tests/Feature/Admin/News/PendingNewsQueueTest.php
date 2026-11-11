<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\PendingNews\Pages\ListPendingNews;
use App\Filament\Resources\PendingNews\PendingNewsResource;
use App\Models\News;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** صف تأیید: دسترسی، برچسب‌ها، شمارنده منو و دکمه‌های تأیید و رد */
class PendingNewsQueueTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_queue_lists_only_pending_news_for_editors(): void
    {
        $author = $this->makePanelUser('reporter');
        $pending = $this->makeNews($author, NewsStatus::Pending);
        $draft = $this->makeNews($author, NewsStatus::Draft);
        $published = $this->makeNews($author, NewsStatus::Published);

        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ListPendingNews::class)
            ->assertCanSeeTableRecords([$pending])
            ->assertCanNotSeeTableRecords([$draft, $published]);
    }

    public function test_queue_is_compact_with_toggleable_extra_columns(): void
    {
        $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $table = Livewire::test(ListPendingNews::class)->instance()->getTable();
        $visible = [];
        $hidden = [];
        foreach ($table->getColumns() as $column) {
            $column->isToggledHiddenByDefault() ? $hidden[] = $column->getName() : $visible[] = $column->getName();
        }

        // پیش‌فرض: تصویر، تیتر (با دسته زیرش)، برچسب‌ها، زمان؛ بقیه با «انتخاب ستون»
        $this->assertSame(['thumb', 'title', 'flags', 'raw_source', 'source', 'published_at'], $visible);
        $this->assertEqualsCanonicalizing(['category', 'author.name', 'status', 'is_breaking', 'views_count', 'reject_reason'], $hidden);
        foreach ($table->getColumns() as $column) {
            if ($column->isToggledHiddenByDefault()) {
                $this->assertTrue($column->isToggleable(), $column->getName());
            }
        }
    }

    public function test_queue_is_forbidden_for_reporters(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        $this->assertFalse(PendingNewsResource::canAccess());
        $this->get(PendingNewsResource::getUrl())->assertForbidden();
    }

    public function test_queue_is_accessible_for_editor_chief_editor_and_super_admin(): void
    {
        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            $this->assertTrue(PendingNewsResource::canAccess(), $role);
            $this->get(PendingNewsResource::getUrl())->assertOk();
        }
    }

    public function test_labels_for_missing_image_and_auto_generated(): void
    {
        $author = $this->makePanelUser('reporter');
        $needsUpload = $this->makeNews($author, NewsStatus::Pending, withImage: false);
        $auto = $this->makeNews($author, NewsStatus::Pending, ['is_auto_generated' => true]);
        $this->makeNews($author, NewsStatus::Pending);

        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $component = Livewire::test(ListPendingNews::class);
        $component->assertTableColumnStateSet('flags', ['نیاز به آپلود'], $needsUpload)
            ->assertTableColumnStateNotSet('flags', ['نیاز به آپلود'], $auto)
            ->assertTableColumnStateSet('source', 'RSS', $auto)
            ->assertSee('نیاز به آپلود');
    }

    public function test_navigation_badge_counts_pending_and_refreshes_on_change(): void
    {
        $author = $this->makePanelUser('reporter');
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $this->assertNull(PendingNewsResource::getNavigationBadge());

        $first = $this->makeNews($author, NewsStatus::Pending);
        $this->makeNews($author, NewsStatus::Pending);
        $this->makeNews($author, NewsStatus::Draft);
        $this->assertSame('۲', PendingNewsResource::getNavigationBadge());

        // مقدار کش‌شده تا وقتی خبری عوض نشده کوئری نمی‌زند
        DB::flushQueryLog();
        DB::enableQueryLog();
        PendingNewsResource::getNavigationBadge();
        $this->assertCount(0, DB::getQueryLog());

        // تغییر وضعیت از طریق save، کش را پاک می‌کند
        $first->status = NewsStatus::Rejected;
        $first->save();
        $this->assertSame('۱', PendingNewsResource::getNavigationBadge());

        // حذف نرم هم شمارنده را به‌روز می‌کند
        News::query()->where('status', NewsStatus::Pending)->firstOrFail()->delete();
        $this->assertNull(PendingNewsResource::getNavigationBadge());
    }

    public function test_approve_publishes_when_image_exists_and_errors_without_image(): void
    {
        $author = $this->makePanelUser('reporter');
        $ok = $this->makeNews($author, NewsStatus::Pending);
        $needsUpload = $this->makeNews($author, NewsStatus::Pending, withImage: false);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ListPendingNews::class)
            ->callTableAction('publish', $ok)
            ->assertNotified('خبر منتشر شد');
        Livewire::test(ListPendingNews::class)
            ->callTableAction('publish', $needsUpload)
            ->assertNotified('انجام نشد');

        $this->assertSame(NewsStatus::Published, $ok->fresh()?->status);
        $this->assertSame(NewsStatus::Pending, $needsUpload->fresh()?->status);
    }

    public function test_reject_from_queue_needs_reason_and_edit_links_to_form(): void
    {
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ListPendingNews::class)
            ->assertTableActionVisible('edit', $news)
            ->callTableAction('reject', $news, ['reason' => ''])
            ->assertHasTableActionErrors(['reason' => 'required']);

        Livewire::test(ListPendingNews::class)
            ->callTableAction('reject', $news, ['reason' => 'عکس نامناسب است']);

        $news->refresh();
        $this->assertSame(NewsStatus::Rejected, $news->status);
        $this->assertSame('عکس نامناسب است', $news->reject_reason);
    }

    public function test_queue_query_count_does_not_grow_with_rows(): void
    {
        $author = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        foreach (range(1, 2) as $_) {
            $this->makeNews($author, NewsStatus::Pending);
        }
        // یک بار گرم‌کردن، تا بارگذاری یک‌باره کش دسترسی‌ها در شمارش نیاید
        Livewire::test(ListPendingNews::class);
        $few = $this->countQueries(fn () => Livewire::test(ListPendingNews::class));

        foreach (range(1, 12) as $_) {
            $this->makeNews($author, NewsStatus::Pending);
        }
        $many = $this->countQueries(fn () => Livewire::test(ListPendingNews::class));

        // بدون N+1: ۱۴ ردیف بیشتر از ۲ ردیف کوئری نمی‌زند
        $this->assertSame($few, $many);
    }

    private function countQueries(\Closure $callback): int
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $callback();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    }
}
