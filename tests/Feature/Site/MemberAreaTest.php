<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Models\Bookmark;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** بخش عضو: پروفایل، تصویر، رمز، ذخیره‌ی خبر و «ذخیره‌های من» */
class MemberAreaTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
        $this->member = User::factory()->create();
    }

    private function published(): News
    {
        $news = $this->makeNews($this->member, NewsStatus::Draft, ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    public function test_member_pages_need_login(): void
    {
        $this->get('/profile')->assertRedirect(route('login'));
        $this->get('/saved')->assertRedirect(route('login'));
        $this->post('/news/1/bookmark')->assertRedirect(route('login'));
    }

    public function test_profile_page_and_dashboard_replacement(): void
    {
        $this->actingAs($this->member)->get('/profile')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/profile')->where('avatarUrl', null)->has('passwordRules'));

        // داشبورد پیش‌فرض starter kit حذف شده است
        $this->actingAs($this->member)->get('/dashboard')->assertNotFound();
        $this->get('/settings/profile')->assertNotFound();
    }

    public function test_password_can_be_changed_with_current_password_only(): void
    {
        $this->actingAs($this->member)->from('/profile')
            ->put('/profile/password', ['current_password' => 'wrong', 'password' => 'Newpass-12345', 'password_confirmation' => 'Newpass-12345'])
            ->assertSessionHasErrors('current_password');

        $this->actingAs($this->member)
            ->put('/profile/password', ['current_password' => 'password', 'password' => 'Newpass-12345', 'password_confirmation' => 'Newpass-12345'])
            ->assertSessionHasNoErrors()->assertRedirect('/profile');

        $this->assertTrue(Hash::check('Newpass-12345', $this->member->fresh()?->password ?? ''));
    }

    public function test_avatar_upload_validates_and_stores_the_image(): void
    {
        Storage::fake('public');

        $this->actingAs($this->member)->post('/profile/avatar', ['avatar' => UploadedFile::fake()->image('me.png', 300, 300)])
            ->assertSessionHasNoErrors()->assertRedirect('/profile');

        $avatar = $this->member->fresh()?->avatar;
        $this->assertNotEmpty($avatar);
        Storage::disk('public')->assertExists((string) $avatar);

        // فایل غیرتصویری رد می‌شود
        $this->actingAs($this->member)->from('/profile')
            ->post('/profile/avatar', ['avatar' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf')])
            ->assertSessionHasErrors('avatar');
    }

    public function test_bookmark_toggle_and_saved_page(): void
    {
        $news = $this->published();
        $draft = $this->makeNews($this->member, NewsStatus::Draft);

        $this->actingAs($this->member)->post('/news/'.$news->id.'/bookmark')->assertRedirect();
        $this->assertSame(1, Bookmark::query()->where('user_id', $this->member->id)->count());

        // دو بار زدن، ذخیره را برمی‌دارد
        $this->actingAs($this->member)->post('/news/'.$news->id.'/bookmark');
        $this->assertSame(0, Bookmark::query()->count());

        $this->actingAs($this->member)->post('/news/'.$draft->id.'/bookmark')->assertNotFound();

        $this->actingAs($this->member)->post('/news/'.$news->id.'/bookmark');
        Cache::flush();
        $this->actingAs($this->member)->get('/saved')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'saved')->has('items', 1)->where('items.0.id', $news->id));

        // وضعیت ذخیره در صفحه‌ی خبر؛ ذخیره‌های یک عضو برای عضو دیگر دیده نمی‌شود
        $this->actingAs($this->member)->get($news->publicPath())->assertInertia(fn (Assert $page) => $page->where('bookmarked', true));
        $other = User::factory()->create();
        $this->actingAs($other)->get($news->publicPath())->assertInertia(fn (Assert $page) => $page->where('bookmarked', false));
        $this->actingAs($other)->get('/saved')->assertInertia(fn (Assert $page) => $page->has('items', 0));
    }

    public function test_unverified_member_can_save_news_when_email_is_disabled(): void
    {
        config(['mail.enabled' => false]);
        $news = $this->published();
        $member = User::factory()->unverified()->create();

        $this->actingAs($member)->post("/news/{$news->id}/bookmark")->assertRedirect();
        $this->assertDatabaseHas('bookmarks', ['user_id' => $member->id, 'news_id' => $news->id]);
        $this->actingAs($member)->get('/saved')->assertOk();
    }

    public function test_unverified_member_must_verify_email_when_email_is_enabled(): void
    {
        config(['mail.enabled' => true]);
        $news = $this->published();
        $member = User::factory()->unverified()->create();

        $this->actingAs($member)->post("/news/{$news->id}/bookmark")->assertRedirect(route('verification.notice'));
        $this->actingAs($member)->get('/saved')->assertRedirect(route('verification.notice'));
        $this->assertDatabaseMissing('bookmarks', ['user_id' => $member->id]);

        // عضو تأییدشده مشکلی ندارد
        $verified = User::factory()->create();
        $this->actingAs($verified)->post("/news/{$news->id}/bookmark")->assertRedirect();
        $this->assertDatabaseHas('bookmarks', ['user_id' => $verified->id]);
    }
}
