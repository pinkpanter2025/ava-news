<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\NewsStatus;
use App\Filament\Resources\NotFoundLogs\NotFoundLogResource;
use App\Filament\Resources\NotFoundLogs\Pages\ListNotFoundLogs;
use App\Filament\Resources\Redirects\Pages\ManageRedirects;
use App\Filament\Resources\Redirects\RedirectResource;
use App\Models\News;
use App\Models\NotFoundLog;
use App\Models\Redirect;
use App\Services\AdminActionException;
use App\Services\Redirects\RedirectService;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** ریدایرکت‌ها و ۴۰۴ در پنل: اعتبارسنجی، حلقه، لیست ۴۰۴، ریدایرکت خودکار هنگام تغییر نامک */
class RedirectManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->withoutDefer();
    }

    private function service(): RedirectService
    {
        return app(RedirectService::class);
    }

    private function expectRejected(callable $callback, string $reason): void
    {
        try {
            $callback();
            $this->fail("باید رد می‌شد: {$reason}");
        } catch (AdminActionException $exception) {
            $this->assertNotSame('', $exception->getMessage(), $reason);
        }
    }

    // ---- اعتبارسنجی ----

    public function test_create_normalizes_paths_and_logs_the_activity(): void
    {
        $editor = $this->makePanelUser('editor');

        $redirect = $this->service()->create('https://ava.test/Old/Page/?a=1#x', '/new//page/', 301, $editor);

        $this->assertSame('/Old/Page', $redirect->from_path);
        $this->assertSame('/new/page', $redirect->to_path);
        $this->assertDatabaseHas('activity_log', ['log_name' => 'redirects', 'event' => 'created']);
    }

    public function test_target_query_is_kept_and_external_targets_are_allowed(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->assertSame('/new?ref=1', $this->service()->create('/a', '/new?ref=1', 301, $editor)->to_path);
        $this->assertSame('https://example.org/x?y=1', $this->service()->create('/b', 'https://example.org/x?y=1', 302, $editor)->to_path);
    }

    public function test_bad_sources_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        $panel = (string) config('admin.path');

        foreach (['/', '', '/storage/file.jpg', '/livewire/update', '/up', '/'.$panel, '/'.$panel.'/login', '/captcha/register', "/bad\x00path", str_repeat('/a', 300)] as $from) {
            $this->expectRejected(fn () => $this->service()->create($from, '/target', 301, $editor), "from={$from}");
        }
        $this->assertSame(0, Redirect::query()->count());
    }

    public function test_bad_targets_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');

        foreach (['', 'javascript:alert(1)', 'data:text/html,x', '//evil.test/x', '\\\\evil', 'ftp://example.org/x', 'relative/path', 'https://user:pass@example.org/', '/has space', "/line\nbreak", '/storage/x', 'https://', 'http://exa mple.org'] as $to) {
            $this->expectRejected(fn () => $this->service()->create('/old', $to, 301, $editor), "to={$to}");
        }
        $this->assertSame(0, Redirect::query()->count());
    }

    public function test_bad_status_and_duplicate_sources_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->service()->create('/old', '/new', 301, $editor);

        foreach ([200, 307, 404, 0] as $status) {
            $this->expectRejected(fn () => $this->service()->create('/other', '/new', $status, $editor), "status={$status}");
        }
        $this->expectRejected(fn () => $this->service()->create('/old/', '/elsewhere', 301, $editor), 'duplicate');
    }

    public function test_redirecting_a_path_to_itself_is_a_loop(): void
    {
        $editor = $this->makePanelUser('editor');

        $this->expectRejected(fn () => $this->service()->create('/same', '/same', 301, $editor), 'self');
        $this->expectRejected(fn () => $this->service()->create('/same', '/same/?x=1', 301, $editor), 'self with query and slash');
    }

    public function test_two_and_three_step_loops_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->service()->create('/a', '/b', 301, $editor);
        $this->service()->create('/b', '/c', 301, $editor);

        $this->expectRejected(fn () => $this->service()->create('/c', '/a', 301, $editor), 'three-step loop');
        $this->expectRejected(fn () => $this->service()->create('/c', '/b', 301, $editor), 'loop into the middle');
        $this->assertSame(2, Redirect::query()->count());

        // مقصد بیرونی هرگز حلقه نیست
        $this->assertSame('https://example.org/', $this->service()->create('/c', 'https://example.org/', 301, $editor)->to_path);
    }

    public function test_editing_cannot_create_a_loop_and_may_keep_its_own_row(): void
    {
        $editor = $this->makePanelUser('editor');
        $first = $this->service()->create('/a', '/b', 301, $editor);
        $this->service()->create('/b', '/c', 301, $editor);

        $this->expectRejected(fn () => $this->service()->update($first, '/a', '/a', 301, $editor), 'edit to self');

        // ویرایش بدون تغییر مبدأ و مقصد (فقط کد) مشکلی ندارد
        $updated = $this->service()->update($first, '/a', '/b', 302, $editor);
        $this->assertSame(302, $updated->status_code);

        // مبدأ را عوض کردن به مسیری که زنجیره را بسته می‌کند
        $this->service()->create('/c', '/d', 301, $editor);
        $this->expectRejected(fn () => $this->service()->update($first, '/d', '/b', 301, $editor), 'edit creating loop');
    }

    public function test_chains_longer_than_the_limit_are_rejected(): void
    {
        $editor = $this->makePanelUser('editor');
        for ($i = 1; $i <= RedirectService::MAX_CHAIN + 1; $i++) {
            Redirect::create(['from_path' => "/step{$i}", 'to_path' => '/step'.($i + 1), 'status_code' => 301]);
        }

        $this->expectRejected(fn () => $this->service()->create('/start', '/step1', 301, $editor), 'long chain');
        $this->assertSame('/step3', $this->service()->create('/start', '/step3', 301, $editor)->to_path);
    }

    public function test_reporter_cannot_manage_redirects(): void
    {
        $reporter = $this->makePanelUser('reporter');

        $this->expectRejected(fn () => $this->service()->create('/old', '/new', 301, $reporter), 'reporter create');

        $redirect = Redirect::create(['from_path' => '/x', 'to_path' => '/y', 'status_code' => 301]);
        $this->expectRejected(fn () => $this->service()->update($redirect, '/x', '/z', 301, $reporter), 'reporter update');

        foreach ([RedirectResource::getUrl(), NotFoundLogResource::getUrl()] as $url) {
            $this->actingAs($reporter, 'admin')->get($url)->assertForbidden();
        }
    }

    // ---- پنل ----

    public function test_redirect_panel_creates_edits_and_deletes(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(ManageRedirects::class)
            ->callAction(TestAction::make('create')->table(), ['from_path' => '/old-url', 'to_path' => '/new-url', 'status_code' => 301])
            ->assertHasNoActionErrors();

        $redirect = Redirect::query()->firstOrFail();
        $this->assertSame(0, $redirect->hits);

        Livewire::test(ManageRedirects::class)
            ->assertCanSeeTableRecords([$redirect])
            ->callAction(TestAction::make('edit')->table($redirect), ['from_path' => '/old-url', 'to_path' => '/newer-url', 'status_code' => 302]);
        $this->assertSame(['/newer-url', 302], [$redirect->fresh()?->to_path, $redirect->fresh()?->status_code]);

        Livewire::test(ManageRedirects::class)->callAction(TestAction::make('delete')->table($redirect));
        $this->assertSame(0, Redirect::query()->count());
    }

    public function test_redirect_panel_shows_service_errors_and_saves_nothing(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Redirect::create(['from_path' => '/a', 'to_path' => '/b', 'status_code' => 301]);

        Livewire::test(ManageRedirects::class)
            ->callAction(TestAction::make('create')->table(), ['from_path' => '/b', 'to_path' => '/a', 'status_code' => 301])
            ->assertNotified('ذخیره نشد');

        Livewire::test(ManageRedirects::class)
            ->callAction(TestAction::make('create')->table(), ['from_path' => '/x', 'to_path' => 'javascript:alert(1)', 'status_code' => 301])
            ->assertNotified('ذخیره نشد');

        $this->assertSame(1, Redirect::query()->count());
    }

    public function test_not_found_list_filters_paths_that_already_have_a_redirect_and_builds_one(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $withRedirect = NotFoundLog::create(['path' => '/has-redirect', 'hits' => 5, 'last_seen_at' => now()]);
        $without = NotFoundLog::create(['path' => '/needs-redirect', 'hits' => 9, 'last_seen_at' => now()]);
        Redirect::create(['from_path' => '/has-redirect', 'to_path' => '/target', 'status_code' => 301]);

        Livewire::test(ListNotFoundLogs::class)
            ->assertCanSeeTableRecords([$without])
            ->assertCanNotSeeTableRecords([$withRedirect])
            ->removeTableFilter('without_redirect')
            ->assertCanSeeTableRecords([$without, $withRedirect])
            ->assertTableActionHidden('createRedirect', $withRedirect)
            ->callAction(TestAction::make('createRedirect')->table($without), ['to_path' => '/good-target', 'status_code' => 301])
            ->assertNotified('ریدایرکت ساخته شد');

        $created = Redirect::query()->where('from_path', '/needs-redirect')->firstOrFail();
        $this->assertSame('/good-target', $created->to_path);

        // لاگ حذف نمی‌شود، فقط از فیلتر پیش‌فرض بیرون می‌رود
        $this->assertNotNull($without->fresh());
        Livewire::test(ListNotFoundLogs::class)->assertCanNotSeeTableRecords([$without]);
    }

    public function test_create_redirect_from_the_404_list_rejects_loops_and_cannot_change_the_source(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $log = NotFoundLog::create(['path' => '/missing', 'hits' => 1, 'last_seen_at' => now()]);

        Livewire::test(ListNotFoundLogs::class)
            ->callAction(TestAction::make('createRedirect')->table($log), ['to_path' => '/missing/', 'status_code' => 301])
            ->assertNotified('ساخته نشد');

        // مبدأ فقط از لاگ می‌آید؛ فیلد from_path در فرم این مودال وجود ندارد
        Livewire::test(ListNotFoundLogs::class)
            ->callAction(TestAction::make('createRedirect')->table($log), ['from_path' => '/hijacked', 'to_path' => '/ok', 'status_code' => 301]);
        $this->assertNull(Redirect::query()->where('from_path', '/hijacked')->first());
        $this->assertNotNull(Redirect::query()->where('from_path', '/missing')->first());
    }

    public function test_404_list_is_read_only_and_escapes_paths(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $log = NotFoundLog::create(['path' => '/<script>alert(1)</script>', 'hits' => 1, 'last_seen_at' => now()]);

        Livewire::test(ListNotFoundLogs::class)->assertCanSeeTableRecords([$log])->assertDontSeeHtml('<script>alert(1)</script>');

        $this->assertFalse(NotFoundLogResource::canCreate());
        $this->assertFalse(NotFoundLogResource::canEdit($log));
        $this->assertFalse(NotFoundLogResource::canDelete($log));
        $this->assertFalse(NotFoundLogResource::canDeleteAny());
    }

    // ---- ریدایرکت خودکار هنگام تغییر نامک ----

    private function changeSlug(News $news, string $locale, string $slug): void
    {
        $news->setTranslation('slug', $locale, $slug)->save();
    }

    public function test_changing_a_published_news_slug_creates_a_301_for_each_changed_language(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['slug' => ['fa' => 'قدیمی', 'en' => 'old-en']]);

        $this->changeSlug($news, 'fa', 'جدید');
        $this->changeSlug($news, 'en', 'new-en');

        $fa = Redirect::query()->where('from_path', "/news/{$news->id}/قدیمی")->firstOrFail();
        $this->assertSame(["/news/{$news->id}/جدید", 301], [$fa->to_path, $fa->status_code]);
        $this->assertSame("/en/news/{$news->id}/new-en", Redirect::query()->where('from_path', "/en/news/{$news->id}/old-en")->firstOrFail()->to_path);
    }

    public function test_the_old_url_really_redirects_over_http(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['slug' => ['fa' => 'قدیمی', 'en' => 'old-en']]);
        $this->changeSlug($news, 'fa', 'جدید');

        $response = $this->get("/news/{$news->id}/".rawurlencode('قدیمی'));

        $response->assertStatus(301);
        $this->assertSame(url("/news/{$news->id}").'/'.rawurlencode('جدید'), $response->headers->get('Location'));
    }

    public function test_no_redirect_for_drafts_unchanged_slugs_or_when_first_published(): void
    {
        $editor = $this->makePanelUser('editor');
        $draft = $this->makeNews($editor, NewsStatus::Draft, ['slug' => ['fa' => 'پیش‌نویس', 'en' => 'draft-en']]);
        $this->changeSlug($draft, 'fa', 'پیش‌نویس-دو');

        $published = $this->makeNews($editor, NewsStatus::Published, ['slug' => ['fa' => 'منتشر', 'en' => 'pub-en']]);
        $published->setTranslation('title', 'fa', 'تیتر تازه')->save();
        $this->changeSlug($published, 'fa', 'منتشر');

        // خبر پیش‌نویس که هم‌زمان با تغییر نامک منتشر می‌شود هنوز آدرس قدیمی نداشته
        $later = $this->makeNews($editor, NewsStatus::Draft, ['slug' => ['fa' => 'قبل', 'en' => 'before-en']]);
        $later->setTranslation('slug', 'fa', 'بعد');
        $later->status = NewsStatus::Published;
        $later->published_at = now();
        $later->save();

        $this->assertSame(0, Redirect::query()->count());
    }

    public function test_repeated_slug_changes_never_build_chains(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['slug' => ['fa' => 'اول', 'en' => 'first-en']]);

        $this->changeSlug($news, 'fa', 'دوم');
        $this->changeSlug($news, 'fa', 'سوم');

        $this->assertEqualsCanonicalizing(
            [["/news/{$news->id}/اول", "/news/{$news->id}/سوم"], ["/news/{$news->id}/دوم", "/news/{$news->id}/سوم"]],
            Redirect::query()->get()->map(fn (Redirect $redirect): array => [$redirect->from_path, $redirect->to_path])->all(),
        );
    }

    public function test_reverting_a_slug_removes_the_redirect_that_would_hide_the_live_page(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['slug' => ['fa' => 'اول', 'en' => 'first-en']]);
        $this->changeSlug($news, 'fa', 'دوم');
        $this->assertNotNull(Redirect::query()->where('from_path', "/news/{$news->id}/اول")->first());

        $this->changeSlug($news, 'fa', 'اول');

        $this->assertNull(Redirect::query()->where('from_path', "/news/{$news->id}/اول")->first());
        $this->assertSame("/news/{$news->id}/اول", Redirect::query()->where('from_path', "/news/{$news->id}/دوم")->firstOrFail()->to_path);
        $this->get("/news/{$news->id}/".rawurlencode('اول'))->assertStatus(404);
    }

    public function test_automatic_redirects_never_form_a_loop(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Published, ['slug' => ['fa' => 'الف', 'en' => 'a-en']]);

        foreach (['ب', 'پ', 'الف', 'ت', 'ب'] as $slug) {
            $this->changeSlug($news, 'fa', $slug);
        }

        $map = Redirect::query()->pluck('to_path', 'from_path')->all();
        foreach ($map as $from => $to) {
            $this->assertNotSame($from, $to);
            $this->assertArrayNotHasKey($to, $map, "زنجیره: {$from} → {$to}");
        }
        $this->assertArrayNotHasKey("/news/{$news->id}/ب", $map);
    }
}
