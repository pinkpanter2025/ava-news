<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Filament\Pages\AiSettings;
use App\Filament\Resources\AiJobs\AiJobResource;
use App\Filament\Resources\AiJobs\Pages\ListAiJobs;
use App\Models\AiJob;
use App\Services\Ai\AiPrompts;
use App\Services\SettingService;
use App\Support\PublicSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** ایجنت هوش مصنوعی: ارائه‌دهنده‌ها، درایورها، امنیت کلید، تست اتصال، تنظیمات، دسترسی مدیر کل */
class AiManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
    }

    // ---- دسترسی ----

    public function test_only_super_admin_can_open_ai_pages(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            foreach ([AiJobResource::getUrl(), AiSettings::getUrl()] as $url) {
                $response = $this->get($url);
                $allowed ? $response->assertOk() : $response->assertForbidden();
            }
        }
    }

    public function test_manually_granting_the_permission_to_another_role_does_not_open_ai_pages(): void
    {
        $chief = $this->makePanelUser('chief_editor');
        $chief->givePermissionTo('ai.manage');
        $this->actingAs($chief, 'admin');

        $this->get(AiSettings::getUrl())->assertForbidden();
    }

    // ---- تنظیمات ----

    public function test_settings_page_shows_defaults_and_saves_through_the_setting_service(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $this->actingAs($admin, 'admin');

        $component = Livewire::test(AiSettings::class)
            ->assertSet('data.budget', 1)
            ->assertSet('data.prompt_rewrite', AiPrompts::default(AiPrompts::REWRITE));

        $component
            ->fillForm(['budget' => '2.5', 'prompt_rewrite' => 'دستور بازنویسی دلخواه و کامل برای آزمایش', 'prompt_translate' => AiPrompts::default('translate'), 'prompt_seo' => AiPrompts::default('seo')])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified('تنظیمات ذخیره شد');

        $settings = app(SettingService::class);
        $this->assertEquals(2.5, $settings->get('ai_daily_budget_usd'));
        $this->assertSame('دستور بازنویسی دلخواه و کامل برای آزمایش', app(AiPrompts::class)->get(AiPrompts::REWRITE));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'ai', 'event' => 'settings_updated']);
    }

    public function test_settings_validation_rejects_bad_budget_and_short_prompts(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        foreach (['-1', 'abc', '1000.5', ''] as $budget) {
            Livewire::test(AiSettings::class)->fillForm(['budget' => $budget])->call('save')->assertHasFormErrors(['budget']);
        }

        Livewire::test(AiSettings::class)->fillForm(['prompt_seo' => 'کوتاه'])->call('save')->assertHasFormErrors(['prompt_seo']);
        Livewire::test(AiSettings::class)->fillForm(['prompt_seo' => str_repeat('الف', AiPrompts::MAX_LENGTH)])->call('save')->assertHasFormErrors(['prompt_seo']);
    }

    public function test_prompt_reset_action_restores_the_default_text(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        app(SettingService::class)->set(AiPrompts::settingKey('translate'), 'یک متن دلخواه برای ترجمه که پیش‌فرض نیست');

        Livewire::test(AiSettings::class)
            ->assertSet('data.prompt_translate', 'یک متن دلخواه برای ترجمه که پیش‌فرض نیست')
            ->callFormComponentAction('prompt_translate', 'reset_translate')
            ->assertSet('data.prompt_translate', AiPrompts::default('translate'));
    }

    public function test_blank_stored_prompt_falls_back_to_the_default_and_rewrite_default_demands_originality(): void
    {
        app(SettingService::class)->set(AiPrompts::settingKey('rewrite'), '   ');
        $prompt = app(AiPrompts::class)->get(AiPrompts::REWRITE);

        $this->assertSame(AiPrompts::default(AiPrompts::REWRITE), $prompt);
        $this->assertStringContainsString('اختصاصی', $prompt);
        $this->assertStringContainsString('کپی', $prompt);
        $this->assertSame('', AiPrompts::default('unknown'));
    }

    public function test_ai_settings_are_never_sent_to_the_public_site(): void
    {
        foreach (['ai_daily_budget_usd', 'ai_prompt_rewrite', 'ai_prompt_translate', 'ai_prompt_seo'] as $key) {
            $this->assertNotContains($key, PublicSettings::KEYS);
        }
    }

    // ---- فهرست کارها ----

    public function test_jobs_list_shows_cost_and_escapes_errors(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $job = AiJob::create(['type' => AiJobType::Rewrite, 'status' => AiJobStatus::Failed, 'cost' => '0.001234', 'tokens_in' => 120, 'tokens_out' => 30, 'error' => '<script>alert(1)</script>']);
        $ok = AiJob::create(['type' => AiJobType::Seo, 'status' => AiJobStatus::Completed, 'cost' => '0.5', 'tokens_in' => 1, 'tokens_out' => 1]);

        Livewire::test(ListAiJobs::class)
            ->assertCanSeeTableRecords([$job, $ok])
            ->assertSee('$0.001234')
            ->assertDontSeeHtml('<script>alert(1)</script>')
            ->filterTable('status', AiJobStatus::Completed->value)
            ->assertCanSeeTableRecords([$ok])
            ->assertCanNotSeeTableRecords([$job]);

        $this->assertFalse(AiJobResource::canCreate());
        $this->assertFalse(AiJobResource::canEdit($job));
        $this->assertFalse(AiJobResource::canDelete($job));
    }
}
