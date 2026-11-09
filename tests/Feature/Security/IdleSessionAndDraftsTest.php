<?php

namespace Tests\Feature\Security;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Http\Middleware\Admin\LogoutIdleAdmin;
use App\Models\FormDraft;
use App\Services\Auth\AdminSecurity;
use App\Services\Drafts\FormDrafts;
use App\Services\SettingService;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/**
 * خروج خودکار هوشمند و پیش‌نویس خودکار:
 * کاربر فعال خارج نمی‌شود، بی‌کار بعد از زمان تنظیم‌شده خارج می‌شود، پایان نشست هنگام ذخیره داده را از بین نمی‌برد،
 * و پیش‌نویس فقط برای خود کاربر بازیابی می‌شود.
 */
class IdleSessionAndDraftsTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function keepaliveUrl(): string
    {
        return route('filament.admin.session.keepalive');
    }

    public function test_active_user_kept_alive_by_the_light_request_is_never_logged_out(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        // سه ساعت کار در صفحه بدون رفتن به صفحه‌ی دیگر: فقط درخواست سبک هر ۵ دقیقه
        foreach (range(1, 36) as $ignored) {
            $this->travel(5)->minutes();
            $this->postJson($this->keepaliveUrl())->assertOk()->assertJsonPath('ok', true);
        }

        $this->get($this->dashboardUrl())->assertOk();
        $this->assertAuthenticated('admin');
    }

    public function test_idle_user_is_logged_out_after_the_configured_minutes(): void
    {
        app(SettingService::class)->set(AdminSecurity::IDLE_KEY, 20);
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())->assertOk();

        $this->travel(19)->minutes();
        $this->postJson($this->keepaliveUrl())->assertOk()->assertJsonPath('idle_seconds', 1200);

        $this->travel(21)->minutes();
        // درخواست Livewire/JSON بعد از پایان نشست ۴۰۱ می‌گیرد (نه ۴۱۹ و نه صفحه‌ی خالی) تا اسکریپت پنجره‌ی ورود را باز کند
        $this->postJson($this->keepaliveUrl())->assertUnauthorized();
        $this->assertGuest('admin');
    }

    public function test_keepalive_reports_remaining_time_and_the_warning_window_is_two_minutes(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl());

        $this->travel(10)->minutes();
        $this->postJson($this->keepaliveUrl())->assertJsonPath('remaining_seconds', 60 * 60);
        $this->assertSame(120, AdminSecurity::WARNING_SECONDS);
        $this->assertLessThanOrEqual(300, AdminSecurity::KEEPALIVE_SECONDS);
    }

    public function test_background_polling_is_not_counted_as_activity(): void
    {
        $poll = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => '{}', 'updates' => [], 'calls' => [['method' => '$refresh', 'params' => []]]]]]);
        $poll->headers->set('X-Livewire', '1');
        $this->assertTrue(LogoutIdleAdmin::isBackgroundRequest($poll));

        $typing = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => '{}', 'updates' => ['data.title.fa' => 'x'], 'calls' => []]]]);
        $typing->headers->set('X-Livewire', '1');
        $this->assertFalse(LogoutIdleAdmin::isBackgroundRequest($typing));

        $save = Request::create('/livewire/update', 'POST', ['components' => [['snapshot' => '{}', 'updates' => [], 'calls' => [['method' => 'save', 'params' => []]]]]]);
        $save->headers->set('X-Livewire', '1');
        $this->assertFalse(LogoutIdleAdmin::isBackgroundRequest($save));
        $this->assertFalse(LogoutIdleAdmin::isBackgroundRequest(Request::create('/dashboard')));
    }

    public function test_session_guard_script_and_settings_are_rendered_only_for_logged_in_staff(): void
    {
        $this->get($this->loginUrl())->assertOk()->assertDontSee('ava-session-config', false);

        $this->actingAs($this->makePanelUser('editor'), 'admin')->get($this->dashboardUrl())
            ->assertOk()
            ->assertSee('ava-session-config', false)
            ->assertSee('به‌دلیل بی‌کاری تا ۲ دقیقه دیگر خارج می‌شوید')
            ->assertSee('ادامه کار')
            ->assertSee('js/admin/session-guard.js', false);
        $this->assertFileExists(public_path('js/admin/session-guard.js'));
    }

    public function test_expired_session_save_loses_nothing_relogin_gives_a_fresh_token_and_the_draft_restores(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $this->actingAs($editor, 'admin')->get($this->dashboardUrl());

        // چند دقیقه کار روی فرم؛ اسکریپت هر ۳۰ ثانیه (و پیش از باز کردن پنجره‌ی ورود) پیش‌نویس را ذخیره کرده است
        $this->travel(3)->minutes();
        $this->postJson(route('filament.admin.drafts.store'), ['key' => 'news:'.$news->id, 'data' => ['title' => ['fa' => 'تیتر نوشته‌شده پیش از پایان نشست']]])->assertOk();

        $this->travel(61)->minutes();
        // ذخیره بعد از پایان نشست: ۴۰۱ JSON (اسکریپت فرم را نگه می‌دارد و پنجره‌ی ورود را باز می‌کند)
        $this->postJson($this->keepaliveUrl())->assertUnauthorized();

        // ورود دوباره: توکن تازه برای ارسال دوباره‌ی همان ذخیره
        $this->actingAs($editor, 'admin');
        $this->getJson(route('filament.admin.session.token'))->assertOk()->assertJsonStructure(['token', 'remaining_seconds']);

        // و اگر صفحه دوباره باز شود، پیش‌نویس با زمانش پیشنهاد و بازیابی می‌شود
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertNotified('پیش‌نویس ذخیره‌شده موجود است')
            ->dispatch('ava-draft-restore')
            ->assertSchemaStateSet(['title.fa' => 'تیتر نوشته‌شده پیش از پایان نشست']);
    }

    public function test_drafts_are_private_validated_and_cleared_after_the_final_save(): void
    {
        $editorA = $this->makePanelUser('editor');
        $editorB = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $news = $this->makeNews($editorA, NewsStatus::Draft);
        $key = 'news:'.$news->id;

        $this->actingAs($editorA, 'admin');
        $this->postJson(route('filament.admin.drafts.store'), ['key' => $key, 'data' => ['title' => ['fa' => 'پیش‌نویس الف'], 'featured_image' => ['x' => 'livewire-file:abc']]])->assertOk();
        $this->postJson(route('filament.admin.drafts.store'), ['key' => '../../etc', 'data' => []])->assertStatus(422);

        // فایل موقت در پیش‌نویس نمی‌ماند
        $this->assertArrayNotHasKey('featured_image', FormDraft::query()->firstOrFail()->data);

        // ویرایشگر ب پیش‌نویس الف را نمی‌بیند
        $this->actingAs($editorB, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->assertNotNotified('پیش‌نویس ذخیره‌شده موجود است');
        $this->assertNull(app(FormDrafts::class)->find($editorB, $key));

        // خبرنگار برای خبر دیگران پیش‌نویس نمی‌سازد
        $this->actingAs($reporter, 'admin');
        $this->postJson(route('filament.admin.drafts.store'), ['key' => $key, 'data' => ['title' => ['fa' => 'x']]])->assertForbidden();

        // ذخیره‌ی نهایی پیش‌نویس را پاک می‌کند
        $this->actingAs($editorA, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['title' => ['fa' => 'تیتر نهایی']])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertDispatched('ava-draft-cleared', key: $key);
        $this->assertNull(app(FormDrafts::class)->find($editorA, $key));
    }

    public function test_new_news_draft_beacon_form_post_and_old_drafts_are_pruned_after_thirty_days(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        // sendBeacon: فرم ساده با _token و data به‌صورت رشته‌ی JSON
        $this->post(route('filament.admin.drafts.store'), ['key' => 'news:new', 'data' => json_encode(['title' => ['fa' => 'خبر تازه']])])->assertOk();
        Livewire::test(CreateNews::class)->assertNotified('پیش‌نویس ذخیره‌شده موجود است');

        $this->travel(31)->days();
        $this->artisan('ava:prune-drafts')->assertSuccessful();
        $this->assertSame(0, FormDraft::query()->count());
    }

    public function test_draft_older_than_the_last_final_save_is_not_offered(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $this->actingAs($editor, 'admin');
        $this->postJson(route('filament.admin.drafts.store'), ['key' => 'news:'.$news->id, 'data' => ['title' => ['fa' => 'قدیمی']]])->assertOk();

        $this->travel(5)->minutes();
        $news->title = ['fa' => 'ذخیره‌ی نهایی تازه‌تر', 'en' => 'x'];
        $news->save();

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->assertNotNotified('پیش‌نویس ذخیره‌شده موجود است');
        $this->assertNotNull(Filament::auth()->user());
    }
}
