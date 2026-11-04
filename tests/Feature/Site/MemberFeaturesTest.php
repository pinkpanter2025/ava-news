<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Filament\Pages\SiteSettings;
use App\Models\Comment;
use App\Models\Feature;
use App\Models\News;
use App\Models\User;
use App\Services\Cache\SiteCache;
use App\Services\FeatureService;
use App\Support\FeatureCatalog;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کلیدهای «ثبت‌نام اعضا» و «ورود اعضا»: صفحه‌ها، نشست، فرم نظر، پنل مدیریت، نسخه‌ی انگلیسی و کش */
class MemberFeaturesTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    private function toggle(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
    }

    private function publishedNews(): News
    {
        $news = $this->makeNews(User::factory()->create(), NewsStatus::Draft, ['published_at' => now()->subHour(), 'en_enabled' => true]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    public function test_both_features_exist_enabled_by_default_and_are_listed_in_members_group(): void
    {
        foreach (['member_registration', 'member_login'] as $key) {
            $this->assertTrue(Feature::query()->where('key', $key)->firstOrFail()->is_enabled);
            $this->assertSame(FeatureCatalog::MEMBERS, FeatureCatalog::groupOf($key));
        }

        $this->get('/register')->assertOk();
        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('features.member_login', true)->where('features.member_registration', true));
    }

    public function test_registration_off_blocks_register_but_members_can_still_log_in(): void
    {
        $this->toggle('member_registration', false);
        $member = User::factory()->create();

        $this->get('/register')->assertForbidden()->assertInertia(fn (Assert $page) => $page
            ->component('site/message')->where('title', 'ثبت‌نام موقتاً غیرفعال است'));
        $this->post('/register', ['name' => 'x', 'email' => 'new@example.com'])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);

        $this->get('/login')->assertOk()->assertInertia(fn (Assert $page) => $page->where('features.member_registration', false));
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertRedirect();
        $this->assertAuthenticatedAs($member);
        $this->get('/profile')->assertOk();
    }

    public function test_login_off_hides_member_area_closes_registration_and_ends_member_sessions(): void
    {
        $news = $this->publishedNews();
        $member = User::factory()->create();
        $this->toggle('member_login', false);

        foreach (['/login', '/register', '/forgot-password'] as $path) {
            $this->get($path)->assertForbidden()->assertInertia(fn (Assert $page) => $page->component('site/message'));
        }
        // مهمان روی مسیرهای عضو اول به صفحه‌ی ورود می‌رود (middleware احراز هویت زودتر اجرا می‌شود) و آنجا پیام می‌گیرد
        $this->get('/profile')->assertRedirect('/login');
        $this->get('/saved')->assertRedirect('/login');
        $this->post("/news/{$news->id}/bookmark")->assertRedirect('/login');
        $this->post('/login', ['email' => $member->email, 'password' => 'password'])->assertForbidden();
        $this->assertGuest();

        // عضوی که قبلاً وارد بوده، با اولین درخواست خارج می‌شود
        $this->actingAs($member);
        $this->get('/')->assertInertia(fn (Assert $page) => $page->where('auth.user', null)->where('features.member_login', false));
        $this->assertFalse(Auth::guard('web')->check());
        $this->get('/profile')->assertRedirect('/login');
    }

    public function test_login_off_returns_comment_form_to_guest_mode(): void
    {
        $news = $this->publishedNews();
        $member = User::factory()->create();
        $this->toggle('member_login', false);

        $this->actingAs($member)->post("/news/{$news->id}/comments", ['body' => 'نظر آزمایشی', 'name' => 'مهمان', 'website' => '']);

        $comment = Comment::query()->where('news_id', $news->id)->first();
        $this->assertNotNull($comment);
        $this->assertNull($comment->user_id);

        $this->get($news->publicPath())->assertInertia(fn (Assert $page) => $page->where('auth.user', null));
    }

    public function test_admin_panel_and_staff_do_not_depend_on_member_features(): void
    {
        $this->toggle('member_login', false);
        $this->toggle('member_registration', false);
        $admin = $this->makePanelUser('super_admin');

        $this->actingAs($admin, 'admin')->get(SiteSettings::getUrl())->assertOk();
        $this->assertAuthenticatedAs($admin, 'admin');

        // عضو وب و کارمند پنل هم‌زمان: بستن عضو، نشست پنل را نمی‌بندد
        $member = User::factory()->create();
        $this->actingAs($member, 'web')->get('/')->assertOk();
        $this->assertFalse(Auth::guard('web')->check());
        $this->assertAuthenticatedAs($admin, 'admin');
        $this->get(SiteSettings::getUrl())->assertOk();
    }

    public function test_english_site_follows_the_flags(): void
    {
        $news = $this->publishedNews();
        $member = User::factory()->create();
        $this->toggle('member_login', false);

        $this->actingAs($member)->get('/en')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('site.locale', 'en')->where('auth.user', null)->where('features.member_login', false));

        $this->actingAs($member)->post("/en/news/{$news->id}/comments", ['body' => 'English comment', 'name' => 'Ann', 'website' => ''])->assertRedirect();
        $this->assertNull(Comment::query()->where('news_id', $news->id)->firstOrFail()->user_id);
    }

    public function test_toggling_refreshes_feature_and_site_caches(): void
    {
        $features = app(FeatureService::class);
        $cache = app(SiteCache::class);
        $features->all();
        $menus = $cache->version(SiteCache::GROUP_MENUS);
        $newsVersion = $cache->version(SiteCache::GROUP_NEWS);

        $this->toggle('member_login', false);

        $this->assertFalse($features->isEnabled('member_login'));
        $this->assertNotSame($menus, $cache->version(SiteCache::GROUP_MENUS));
        $this->assertNotSame($newsVersion, $cache->version(SiteCache::GROUP_NEWS));

        $this->toggle('member_login', true);
        $this->assertTrue($features->isEnabled('member_login'));
    }
}
