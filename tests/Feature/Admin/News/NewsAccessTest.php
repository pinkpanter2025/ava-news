<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\News;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** دسترسی هر نقش به اخبار: فهرست، ویرایش، حذف، سطل بازیافت */
class NewsAccessTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_reporter_list_contains_only_own_news(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $mine = $this->makeNews($reporter);
        $theirs = $this->makeNews($this->makePanelUser('reporter'));

        $this->actingAs($reporter, 'admin');
        Livewire::test(ListNews::class)
            ->assertCanSeeTableRecords([$mine])
            ->assertCanNotSeeTableRecords([$theirs]);
    }

    public function test_editor_list_contains_every_news(): void
    {
        $a = $this->makeNews($this->makePanelUser('reporter'));
        $b = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Pending);

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListNews::class)->assertCanSeeTableRecords([$a, $b]);
    }

    public function test_reporter_cannot_open_other_reporters_news_by_url(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $theirs = $this->makeNews($this->makePanelUser('reporter'));

        $this->actingAs($reporter, 'admin')
            ->get(NewsResource::getUrl('edit', ['record' => $theirs]))
            ->assertNotFound();
    }

    public function test_reporter_can_edit_own_news_only_in_draft_or_rejected(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        foreach ([NewsStatus::Draft, NewsStatus::Rejected] as $status) {
            $this->get(NewsResource::getUrl('edit', ['record' => $this->makeNews($reporter, $status)]))->assertOk();
        }

        foreach ([NewsStatus::Pending, NewsStatus::Scheduled, NewsStatus::Published] as $status) {
            $this->get(NewsResource::getUrl('edit', ['record' => $this->makeNews($reporter, $status)]))->assertForbidden();
        }
    }

    public function test_reporter_save_fails_when_news_moved_to_pending_after_page_opened(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);
        $this->actingAs($reporter, 'admin');

        $component = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);
        $news->update(['status' => NewsStatus::Pending]);

        $original = $news->getTranslation('title', 'fa');
        // سرور با ۴۰۳ جواب می‌دهد و Livewire آن را به‌صورت خطا برمی‌گرداند
        $this->swallowRefusal(fn () => $component->fillForm(['title' => ['fa' => 'تغییر بعد از ارسال']])->call('save'));

        $this->assertSame($original, $news->fresh()?->getTranslation('title', 'fa'));
    }

    public function test_editor_can_edit_news_in_any_status(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $author = $this->makePanelUser('reporter');

        foreach (NewsStatus::cases() as $status) {
            $this->get(NewsResource::getUrl('edit', ['record' => $this->makeNews($author, $status)]))->assertOk();
        }
    }

    /** اجرای تلاش غیرمجاز؛ رد شدن به‌صورت خطا یا بی‌اثر ماندن هر دو قابل قبول است و نتیجه را بعداً از دیتابیس می‌سنجیم */
    private function swallowRefusal(\Closure $attempt): void
    {
        try {
            $attempt();
        } catch (\Throwable) {
            // انتظار می‌رود: درخواست رد شده است
        }
    }

    /** @return array<string, array{string, array<string, bool>}> */
    public static function abilityMatrix(): array
    {
        return [
            'reporter' => ['reporter', ['viewAny' => true, 'create' => true, 'publish' => false, 'reject' => false, 'delete' => false, 'restore' => false, 'forceDelete' => false]],
            'editor' => ['editor', ['viewAny' => true, 'create' => true, 'publish' => true, 'reject' => true, 'delete' => true, 'restore' => true, 'forceDelete' => false]],
            'chief_editor' => ['chief_editor', ['viewAny' => true, 'create' => true, 'publish' => true, 'reject' => true, 'delete' => true, 'restore' => true, 'forceDelete' => false]],
            'super_admin' => ['super_admin', ['viewAny' => true, 'create' => true, 'publish' => true, 'reject' => true, 'delete' => true, 'restore' => true, 'forceDelete' => true]],
        ];
    }

    /** @param array<string, bool> $expected */
    #[DataProvider('abilityMatrix')]
    public function test_policy_matrix_per_role(string $role, array $expected): void
    {
        $user = $this->makePanelUser($role);
        $news = $this->makeNews($user);

        foreach ($expected as $ability => $allowed) {
            $arguments = $ability === 'viewAny' || $ability === 'create' ? [News::class] : [$news];

            $this->assertSame($allowed, Gate::forUser($user)->allows($ability, $arguments), "{$role}: {$ability}");
        }
    }

    public function test_reporter_cannot_see_or_use_publish_actions_or_bulk_actions(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);
        $this->actingAs($reporter, 'admin');

        Livewire::test(ListNews::class)
            ->assertTableActionHidden('publish', $news)
            ->assertTableActionHidden('schedule', $news)
            ->assertTableActionHidden('reject', $news)
            ->assertTableActionVisible('submit', $news);

        // حتی با فراخوانی مستقیم Livewire (دور زدن UI) خبر منتشر نمی‌شود
        $this->swallowRefusal(fn () => Livewire::test(ListNews::class)
            ->call('mountTableAction', 'publish', (string) $news->getKey())
            ->call('callMountedTableAction'));
        $this->swallowRefusal(fn () => Livewire::test(ListNews::class)
            ->set('selectedTableRecords', [(string) $news->getKey()])
            ->call('mountTableBulkAction', 'bulkPublish')
            ->call('callMountedTableBulkAction'));

        $this->assertSame(NewsStatus::Draft, $news->fresh()?->status);
    }

    public function test_reporter_cannot_publish_edited_news_via_status_field_tampering(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);
        $this->actingAs($reporter, 'admin');

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->set('data.status', 'published')
            ->set('data.published_at', now()->toDateTimeString())
            ->call('save');

        $news->refresh();
        $this->assertSame(NewsStatus::Draft, $news->status);
        $this->assertNull($news->published_at);
    }

    public function test_reporter_cannot_delete_even_own_draft(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);
        $this->actingAs($reporter, 'admin');

        Livewire::test(ListNews::class)->assertTableActionHidden('delete', $news);
        $this->assertFalse(Gate::forUser($reporter)->allows('delete', $news));
    }

    public function test_editor_restores_from_trash_but_only_super_admin_force_deletes(): void
    {
        $author = $this->makePanelUser('reporter');
        $news = $this->makeNews($author);
        $news->delete();

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListNews::class)
            ->filterTable('trashed', 0)
            ->assertTableActionVisible('restore', $news)
            ->assertTableActionHidden('forceDelete', $news)
            ->callTableAction('restore', $news);

        $this->assertNotSoftDeleted($news);

        $news->delete();
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListNews::class)
            ->filterTable('trashed', 0)
            ->assertTableActionHidden('forceDelete', $news);
        $this->assertSoftDeleted($news);

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ListNews::class)
            ->filterTable('trashed', 0)
            ->callTableAction('forceDelete', $news);
        $this->assertModelMissing($news);
    }

    public function test_reporter_has_no_trash_filter_and_cannot_restore(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($reporter);
        $news->delete();
        $this->actingAs($reporter, 'admin');

        Livewire::test(ListNews::class)->assertTableFilterHidden('trashed');
        $this->assertFalse(Gate::forUser($reporter)->allows('view', $news));
        $this->get(NewsResource::getUrl('edit', ['record' => $news]))->assertForbidden();
    }
}
