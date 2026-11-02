<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\CommentStatus;
use App\Enums\NewsStatus;
use App\Filament\Resources\Comments\CommentResource;
use App\Filament\Resources\Comments\Pages\ListComments;
use App\Models\Comment;
use App\Models\News;
use App\Services\AdminActionException;
use App\Services\Comments\CommentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** مدیریت نظرها: فیلتر، تأیید/رد تکی و گروهی، پاسخ رسمی «آوا نیوز»، پاک‌سازی متن، badge و حذف نرم */
class CommentManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private News $news;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft);
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeComment(array $overrides = []): Comment
    {
        return Comment::create($overrides + [
            'news_id' => $this->news->id,
            'guest_name' => 'مهمان',
            'guest_email' => 'guest@example.com',
            'body' => 'نظر آزمایشی',
            'ip' => '10.0.0.1',
        ]);
    }

    public function test_only_editors_and_above_can_open_the_page(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(CommentResource::canAccess());
        $this->get(CommentResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(CommentResource::canAccess(), $role);
            $this->get(CommentResource::getUrl())->assertOk();
        }
    }

    public function test_list_filters_by_status_news_and_search(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $otherNews = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft);
        $pending = $this->makeComment(['body' => 'منتظر']);
        $approved = $this->makeComment(['body' => 'تأییدشده', 'status' => CommentStatus::Approved]);
        $onOther = $this->makeComment(['body' => 'خبر دیگر', 'news_id' => $otherNews->id, 'guest_name' => 'رضا']);

        Livewire::test(ListComments::class)
            ->assertCanSeeTableRecords([$pending, $approved, $onOther])
            ->filterTable('status', CommentStatus::Approved->value)
            ->assertCanSeeTableRecords([$approved])
            ->assertCanNotSeeTableRecords([$pending, $onOther]);

        Livewire::test(ListComments::class)
            ->filterTable('news_id', $otherNews->id)
            ->assertCanSeeTableRecords([$onOther])
            ->assertCanNotSeeTableRecords([$pending, $approved]);

        Livewire::test(ListComments::class)
            ->searchTable('رضا')
            ->assertCanSeeTableRecords([$onOther])
            ->assertCanNotSeeTableRecords([$pending]);
    }

    public function test_email_and_ip_are_shown_in_panel_but_hidden_in_json(): void
    {
        $comment = $this->makeComment();

        $this->assertArrayNotHasKey('guest_email', $comment->toArray());
        $this->assertArrayNotHasKey('ip', $comment->toArray());
        $this->assertArrayNotHasKey('user_id', $comment->toArray());

        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListComments::class)
            ->assertSee('guest@example.com')
            ->assertSee('10.0.0.1');
    }

    public function test_badge_counts_pending_comments_and_refreshes_on_change(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->assertNull(CommentResource::getNavigationBadge());

        $first = $this->makeComment();
        $this->makeComment();
        $this->assertSame('۲', CommentResource::getNavigationBadge());

        $first->status = CommentStatus::Approved;
        $first->save();
        $this->assertSame('۱', CommentResource::getNavigationBadge());

        $first->delete();
        $this->makeComment()->delete();
        $this->assertSame('۱', CommentResource::getNavigationBadge());
    }

    public function test_single_approve_and_reject(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $comment = $this->makeComment();

        Livewire::test(ListComments::class)->callTableAction('approve', $comment)->assertNotified();
        $this->assertSame(CommentStatus::Approved, $comment->fresh()?->status);

        Livewire::test(ListComments::class)->callTableAction('reject', $comment)->assertNotified();
        $this->assertSame(CommentStatus::Rejected, $comment->fresh()?->status);
    }

    public function test_bulk_moderation_saves_each_comment_separately(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $comments = [$this->makeComment(), $this->makeComment(), $this->makeComment()];

        // هر save() یک بار observer را اجرا می‌کند؛ اجرای گروهی با یک UPDATE همه رکوردها نمی‌تواند این شمارش را بدهد
        $saved = 0;
        Comment::saved(function () use (&$saved): void {
            $saved++;
        });

        Livewire::test(ListComments::class)->callTableBulkAction('bulkApprove', $comments);

        $this->assertSame(3, $saved);
        $this->assertSame(3, Comment::query()->where('status', CommentStatus::Approved)->count());

        Livewire::test(ListComments::class)->callTableBulkAction('bulkReject', [$comments[0], $comments[1]]);
        $this->assertSame(2, Comment::query()->where('status', CommentStatus::Rejected)->count());
    }

    public function test_reply_creates_an_approved_staff_reply_under_the_comment(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $parent = $this->makeComment(['status' => CommentStatus::Approved]);

        Livewire::test(ListComments::class)
            ->callTableAction('reply', $parent, ['body' => 'ممنون از نظر شما'])
            ->assertNotified();

        $reply = Comment::query()->where('parent_id', $parent->id)->sole();
        $this->assertTrue($reply->is_staff_reply);
        $this->assertSame(CommentStatus::Approved, $reply->status);
        $this->assertSame($this->news->id, $reply->news_id);
        $this->assertSame($editor->id, $reply->user_id);
        $this->assertNull($reply->guest_name);
        $this->assertSame('ممنون از نظر شما', $reply->body);
        $this->assertSame('پاسخ آوا نیوز', $reply->displayName());
        // نام کاربر داخلی در JSON عمومی نمی‌آید
        $this->assertArrayNotHasKey('user_id', $reply->toArray());
    }

    public function test_reply_is_only_for_approved_top_level_comments(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $pending = $this->makeComment();
        $approved = $this->makeComment(['status' => CommentStatus::Approved]);
        $reply = app(CommentService::class)->reply($approved, 'پاسخ', $editor);

        // دکمه برای نظر منتظر تأیید و برای پاسخ دیده نمی‌شود
        Livewire::test(ListComments::class)
            ->assertTableActionHidden('reply', $pending)
            ->assertTableActionHidden('reply', $reply)
            ->assertTableActionVisible('reply', $approved);

        // سمت سرور هم رد می‌شود (درخواست دستکاری‌شده)
        foreach ([$pending, $reply] as $target) {
            try {
                app(CommentService::class)->reply($target, 'پاسخ به پاسخ', $editor);
                $this->fail('پاسخ باید رد شود');
            } catch (AdminActionException) {
                $this->assertSame(0, Comment::query()->where('parent_id', $target->id)->count());
            }
        }

        // نظر حذف‌شده هم پاسخ نمی‌گیرد
        $approved->delete();
        $this->expectException(AdminActionException::class);
        app(CommentService::class)->reply($approved, 'دیر شده', $editor);
    }

    public function test_reply_is_only_for_editors_and_above(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $approved = $this->makeComment(['status' => CommentStatus::Approved]);

        $this->assertFalse($reporter->can('reply', $approved));
        $this->assertTrue($this->makePanelUser('editor')->can('reply', $approved));

        $this->expectException(AdminActionException::class);
        app(CommentService::class)->reply($approved, 'پاسخ', $reporter);
    }

    public function test_comment_text_is_stored_as_plain_text(): void
    {
        $comment = $this->makeComment([
            'body' => '<script>alert(1)</script><b>سلام</b> <img src=x onerror=alert(1)>  دنیا &lt;i&gt;  ',
            'guest_name' => "  <i>رضا</i>\n  احمدی ",
        ]);
        $comment = $comment->fresh();

        $this->assertNotNull($comment);
        $this->assertSame('سلام دنیا i', $comment->body);
        $this->assertSame('رضا احمدی', $comment->guest_name);
        $this->assertStringNotContainsString('<', $comment->body);
        $this->assertStringNotContainsString('onerror', $comment->body);

        // مسیر دیگری که نظر می‌سازد (مثلاً update) هم متن را پاک می‌کند
        $comment->update(['body' => '<a href="javascript:alert(1)">لینک</a>']);
        $this->assertSame('لینک', $comment->fresh()?->body);
    }

    public function test_soft_delete_and_restore_for_editors(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $comment = $this->makeComment();

        Livewire::test(ListComments::class)->callTableAction('delete', $comment);
        $this->assertSoftDeleted($comment);
        $this->assertSame(1, DB::table('comments')->count());

        Livewire::test(ListComments::class)
            ->filterTable('trashed', true)
            ->callTableAction('restore', $comment);
        $this->assertNull($comment->fresh()?->deleted_at);
    }
}
