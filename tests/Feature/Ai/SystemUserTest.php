<?php

namespace Tests\Feature\Ai;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Models\News;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\EditorialUserSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کاربر سیستمی «تحریریه آوا نیوز»، حذف جدول ارائه‌دهنده‌ها و لینک منبع فقط در پنل */
class SystemUserTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_editorial_user_is_seeded_once_with_the_editor_role(): void
    {
        $this->seed(EditorialUserSeeder::class);

        $user = User::query()->where('is_system', true)->firstOrFail();
        $this->assertSame(1, User::query()->where('is_system', true)->count());
        $this->assertSame('تحریریه آوا نیوز', $user->name);
        $this->assertTrue($user->hasRole('editor'));
        $this->assertTrue($user->is_active);
    }

    public function test_editorial_user_can_never_log_in_to_the_site_or_the_panel(): void
    {
        $user = User::query()->where('is_system', true)->firstOrFail();
        // حتی اگر رمزش معلوم باشد
        $user->forceFill(['password' => Hash::make('known-password-1234')])->save();

        $this->post('/login', ['email' => $user->email, 'password' => 'known-password-1234'])->assertSessionHasErrors();
        $this->assertGuest();

        $this->assertFalse($user->canAccessPanel(Filament::getPanel('admin')));

        // نشست قبلی (مثلاً با ساخت دستی) هم با اولین درخواست بسته می‌شود
        $this->actingAs($user)->get('/')->assertRedirect();
        $this->assertGuest();
    }

    public function test_ai_providers_table_is_gone(): void
    {
        $this->assertFalse(Schema::hasTable('ai_providers'));
    }

    public function test_source_link_is_shown_only_to_editors_and_up_in_the_panel_form(): void
    {
        $author = $this->makePanelUser('reporter');
        $news = $this->makeNews($author, NewsStatus::Draft);
        $news->source_url = 'https://source.example.net/original?x=1';
        $news->save();

        $this->actingAs($this->makePanelUser('editor'), 'admin')
            ->get(NewsResource::getUrl('edit', ['record' => $news]))
            ->assertOk()
            ->assertSee('https://source.example.net/original?x=1', false);

        // خبرنگار مالک خبر فرم را می‌بیند ولی لینک منبع را نه
        $this->actingAs($author, 'admin')
            ->get(NewsResource::getUrl('edit', ['record' => $news]))
            ->assertOk()
            ->assertDontSee('source.example.net', false);

        // در سایت عمومی هرگز نمی‌آید
        $this->assertArrayNotHasKey('source_url', $news->toArray());
        $this->assertInstanceOf(News::class, $news);
    }
}
