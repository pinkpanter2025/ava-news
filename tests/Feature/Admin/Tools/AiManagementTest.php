<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\AiJobStatus;
use App\Enums\AiJobType;
use App\Filament\Pages\AiSettings;
use App\Filament\Resources\AiJobs\AiJobResource;
use App\Filament\Resources\AiJobs\Pages\ListAiJobs;
use App\Filament\Resources\AiProviders\AiProviderResource;
use App\Filament\Resources\AiProviders\Pages\ManageAiProviders;
use App\Models\AiJob;
use App\Models\AiProvider;
use App\Models\Page;
use App\Services\Ai\AiConnectionTester;
use App\Services\Ai\AiDriverRegistry;
use App\Services\Ai\AiException;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\Contracts\AiDriver;
use App\Services\SettingService;
use App\Support\PublicSettings;
use Database\Seeders\AiProviderSeeder;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** ایجنت هوش مصنوعی: ارائه‌دهنده‌ها، درایورها، امنیت کلید، تست اتصال، تنظیمات، دسترسی مدیر کل */
class AiManagementTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'sk-test-SECRET-key-1234567890abcd';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        RateLimiter::clear('ai-connection-test:1');
    }

    /**
     * Http::fake تکراری در یک تست stub قبلی را نگه می‌دارد (اولین stub منطبق برنده است)؛ پس نمونه Http تازه ساخته می‌شود.
     *
     * @param  array<string, mixed>  $stubs
     */
    private function freshHttp(array $stubs): void
    {
        // نمونه‌ی Factory در container singleton است و stubهای قبلی را نگه می‌دارد؛ باید از container هم فراموش شود
        app()->forgetInstance(Factory::class);
        Facade::clearResolvedInstance(Factory::class);
        Http::fake($stubs);
    }

    private function provider(array $overrides = []): AiProvider
    {
        return AiProvider::create($overrides + [
            'name' => 'DeepSeek',
            'driver' => 'deepseek',
            'model' => 'deepseek-flash',
            'api_key' => self::SECRET,
            'is_active' => true,
            'is_default' => false,
        ]);
    }

    // ---- درایورها ----

    public function test_registry_discovers_all_drivers_from_the_drivers_folder(): void
    {
        $registry = app(AiDriverRegistry::class);

        $this->assertSame(['anthropic', 'deepseek', 'gemini', 'openai'], array_keys($registry->all()));
        $this->assertContainsOnlyInstancesOf(AiDriver::class, $registry->all());
        $this->assertSame('deepseek-flash', $registry->find('deepseek')?->defaultModel());
        $this->assertNull($registry->find('nope'));
        $this->assertArrayHasKey('deepseek', $registry->options());
    }

    public function test_deepseek_uses_the_openai_compatible_endpoint_with_bearer_token(): void
    {
        Http::fake(['https://api.deepseek.com/chat/completions' => Http::response([
            'choices' => [['message' => ['content' => 'OK']]],
            'usage' => ['prompt_tokens' => 11, 'completion_tokens' => 2],
        ])]);

        $result = app(AiDriverRegistry::class)->find('deepseek')?->chat($this->provider(), 'sys', 'hello', 50);

        $this->assertSame('OK', $result?->text);
        $this->assertSame([11, 2], [$result?->tokensIn, $result?->tokensOut]);
        Http::assertSent(function ($request): bool {
            return $request->url() === 'https://api.deepseek.com/chat/completions'
                && $request->hasHeader('Authorization', 'Bearer '.self::SECRET)
                && $request['model'] === 'deepseek-flash'
                && $request['messages'][0] === ['role' => 'system', 'content' => 'sys']
                && $request['messages'][1] === ['role' => 'user', 'content' => 'hello']
                && $request['max_tokens'] === 50;
        });
    }

    public function test_other_drivers_use_their_own_endpoints(): void
    {
        Http::fake([
            'https://api.openai.com/v1/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'a']]], 'usage' => []]),
            'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions' => Http::response(['choices' => [['message' => ['content' => 'b']]], 'usage' => []]),
            'https://api.anthropic.com/v1/messages' => Http::response(['content' => [['text' => 'c']], 'usage' => ['input_tokens' => 5, 'output_tokens' => 1]]),
        ]);
        $registry = app(AiDriverRegistry::class);

        $this->assertSame('a', $registry->find('openai')?->chat($this->provider(['driver' => 'openai']), 's', 'u')->text);
        $this->assertSame('b', $registry->find('gemini')?->chat($this->provider(['driver' => 'gemini']), 's', 'u')->text);

        $claude = $registry->find('anthropic')?->chat($this->provider(['driver' => 'anthropic', 'model' => 'claude-x']), 'sys', 'u');
        $this->assertSame('c', $claude?->text);
        $this->assertSame([5, 1], [$claude?->tokensIn, $claude?->tokensOut]);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.anthropic.com/v1/messages'
            && $request->hasHeader('x-api-key', self::SECRET)
            && $request->hasHeader('anthropic-version')
            && $request['system'] === 'sys'
            && $request['model'] === 'claude-x');
    }

    public function test_driver_errors_are_persian_and_never_contain_the_key(): void
    {
        $driver = app(AiDriverRegistry::class)->find('deepseek');
        $provider = $this->provider();

        foreach ([
            [401, 'کلید API نامعتبر'],
            [402, 'اعتبار'],
            [404, 'مدل'],
            [429, 'سقف'],
            [500, 'موقتاً'],
        ] as [$status, $expected]) {
            $this->freshHttp(['*' => Http::response(['error' => ['message' => 'bad key '.self::SECRET.' <b>x</b>']], $status)]);

            try {
                $driver?->chat($provider, 's', 'u');
                $this->fail('باید خطا بدهد.');
            } catch (AiException $exception) {
                $this->assertStringContainsString($expected, $exception->getMessage());
                $this->assertStringNotContainsString(self::SECRET, $exception->getMessage());
                $this->assertStringNotContainsString('<b>', $exception->getMessage());
            }
        }
    }

    public function test_connection_failures_empty_answers_and_missing_key_are_reported(): void
    {
        $driver = app(AiDriverRegistry::class)->find('deepseek');

        Http::fake(['*' => fn () => throw new ConnectionException('timeout')]);
        try {
            $driver?->chat($this->provider(), 's', 'u');
            $this->fail('باید خطا بدهد.');
        } catch (AiException $exception) {
            $this->assertStringContainsString('اتصال', $exception->getMessage());
        }

        $this->freshHttp(['*' => Http::response(['choices' => [['message' => ['content' => '  ']]]])]);
        try {
            $driver?->chat($this->provider(), 's', 'u');
            $this->fail('باید خطا بدهد.');
        } catch (AiException $exception) {
            $this->assertStringContainsString('خالی', $exception->getMessage());
        }

        $this->freshHttp([]);
        try {
            $driver?->chat($this->provider(['api_key' => null]), 's', 'u');
            $this->fail('باید خطا بدهد.');
        } catch (AiException $exception) {
            $this->assertStringContainsString('کلید API', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    // ---- امنیت کلید ----

    public function test_key_is_encrypted_in_the_database_hidden_in_json_and_masked_in_the_ui(): void
    {
        $provider = $this->provider();

        $raw = (string) DB::table('ai_providers')->where('id', $provider->id)->value('api_key');
        $this->assertNotSame(self::SECRET, $raw);
        $this->assertStringNotContainsString('SECRET', $raw);

        $this->assertSame(self::SECRET, $provider->fresh()?->plainKey());
        $this->assertStringNotContainsString(self::SECRET, (string) json_encode($provider->fresh()?->toArray()));
        $this->assertSame('••••••••abcd', $provider->fresh()?->maskedKey());
        $this->assertSame('ثبت نشده', $this->provider(['api_key' => null, 'name' => 'x'])->maskedKey());
        $this->assertSame('••••••••', $this->provider(['api_key' => 'short', 'name' => 'y'])->maskedKey());
    }

    public function test_undecryptable_key_is_treated_as_missing_without_crashing(): void
    {
        $provider = $this->provider();
        DB::table('ai_providers')->where('id', $provider->id)->update(['api_key' => 'garbage-not-encrypted']);

        $this->assertNull($provider->fresh()?->plainKey());
        $this->assertSame('ثبت نشده', $provider->fresh()?->maskedKey());
    }

    public function test_key_never_appears_in_the_panel_html_or_the_activity_log(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $provider = $this->provider();

        Livewire::test(ManageAiProviders::class)
            ->assertCanSeeTableRecords([$provider])
            ->assertSee('abcd')
            ->assertDontSee(self::SECRET)
            ->mountTableAction('edit', $provider)
            ->assertDontSee(self::SECRET);

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('edit')->table($provider), ['name' => 'جدید', 'driver' => 'deepseek', 'model' => 'deepseek-flash', 'api_key' => 'sk-new-NEWSECRET-9999']);

        $logs = (string) json_encode(Activity::query()->get()->map->getAttributes()->all(), JSON_UNESCAPED_UNICODE);
        $this->assertStringNotContainsString('NEWSECRET', $logs);
        $this->assertStringNotContainsString('SECRET-key', $logs);
        $this->assertStringContainsString('api_key_changed', $logs);
    }

    public function test_edit_with_blank_key_keeps_the_key_and_with_new_key_replaces_it(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $provider = $this->provider();

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('edit')->table($provider), ['name' => 'نام تازه', 'driver' => 'deepseek', 'model' => 'deepseek-flash', 'api_key' => '']);
        $this->assertSame(self::SECRET, $provider->fresh()?->plainKey());
        $this->assertSame('نام تازه', $provider->fresh()?->name);

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('edit')->table($provider), ['name' => 'نام تازه', 'driver' => 'deepseek', 'model' => 'deepseek-flash', 'api_key' => 'sk-replaced-0000']);
        $this->assertSame('sk-replaced-0000', $provider->fresh()?->plainKey());
    }

    // ---- فرم ارائه‌دهنده ----

    public function test_create_form_validates_and_fills_default_model_from_the_driver(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), ['name' => '', 'driver' => 'unknown', 'model' => ''])
            ->assertHasActionErrors(['name', 'driver', 'model']);

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), ['name' => 'Gemini', 'driver' => 'gemini', 'model' => 'gemini-2.5-flash', 'api_key' => 'abc-123-key-xyz', 'is_active' => true])
            ->assertHasNoActionErrors();

        $created = AiProvider::query()->where('driver', 'gemini')->firstOrFail();
        $this->assertTrue($created->is_active);
        $this->assertSame('abc-123-key-xyz', $created->plainKey());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'ai', 'event' => 'created']);
    }

    public function test_only_one_provider_can_be_default(): void
    {
        $first = $this->provider(['name' => 'اول', 'is_default' => true]);
        $second = $this->provider(['name' => 'دوم', 'driver' => 'openai']);

        $second->update(['is_default' => true]);

        $this->assertFalse($first->fresh()?->is_default);
        $this->assertTrue($second->fresh()?->is_default);
        $this->assertSame(1, AiProvider::query()->where('is_default', true)->count());

        $third = $this->provider(['name' => 'سوم', 'driver' => 'gemini', 'is_default' => true]);
        $this->assertSame([$third->id], AiProvider::query()->where('is_default', true)->pluck('id')->all());
    }

    public function test_delete_removes_the_provider_and_logs_without_the_key(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $provider = $this->provider();

        Livewire::test(ManageAiProviders::class)->callAction(TestAction::make('delete')->table($provider));

        $this->assertNull(AiProvider::query()->find($provider->id));
        $this->assertStringNotContainsString('SECRET', (string) json_encode(Activity::query()->where('event', 'deleted')->get()->map->getAttributes()->all()));
    }

    // ---- تست اتصال ----

    public function test_connection_test_succeeds_and_reports_failure_in_persian(): void
    {
        $actor = $this->makePanelUser('super_admin');
        $provider = $this->provider();
        $tester = app(AiConnectionTester::class);

        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'OK']]], 'usage' => ['prompt_tokens' => 9, 'completion_tokens' => 1]])]);
        $ok = $tester->test($provider, $actor);
        $this->assertTrue($ok['ok']);
        $this->assertStringContainsString('9', $ok['message']);

        $this->freshHttp(['*' => Http::response([], 401)]);
        $bad = $tester->test($provider, $actor);
        $this->assertFalse($bad['ok']);
        $this->assertStringContainsString('نامعتبر', $bad['message']);
        $this->assertStringNotContainsString(self::SECRET, $bad['message']);

        $this->assertFalse($tester->test($this->provider(['name' => 'x', 'driver' => 'ghost']), $actor)['ok']);
    }

    public function test_connection_test_is_rate_limited_per_user(): void
    {
        $actor = $this->makePanelUser('super_admin');
        RateLimiter::clear('ai-connection-test:'.$actor->id);
        $provider = $this->provider();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'OK']]], 'usage' => []])]);
        $tester = app(AiConnectionTester::class);

        for ($i = 0; $i < AiConnectionTester::MAX_PER_MINUTE; $i++) {
            $this->assertTrue($tester->test($provider, $actor)['ok']);
        }

        $blocked = $tester->test($provider, $actor);
        $this->assertFalse($blocked['ok']);
        $this->assertStringContainsString('تعداد', $blocked['message']);
        Http::assertSentCount(AiConnectionTester::MAX_PER_MINUTE);
    }

    public function test_connection_test_button_in_the_panel(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $provider = $this->provider();
        Http::fake(['*' => Http::response(['choices' => [['message' => ['content' => 'OK']]], 'usage' => []])]);

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('testConnection')->table($provider))
            ->assertNotified('اتصال موفق بود');
    }

    // ---- دسترسی ----

    public function test_only_super_admin_can_open_ai_pages(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            foreach ([AiProviderResource::getUrl(), AiJobResource::getUrl(), AiSettings::getUrl()] as $url) {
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

        $this->get(AiProviderResource::getUrl())->assertForbidden();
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

    // ---- seeder ----

    public function test_seeder_creates_the_inactive_keyless_default_deepseek_row_once(): void
    {
        $this->seed(AiProviderSeeder::class);
        $this->seed(AiProviderSeeder::class);

        $row = AiProvider::query()->sole();
        $this->assertSame(['deepseek', 'deepseek-flash', false, true], [$row->driver, $row->model, $row->is_active, $row->is_default]);
        $this->assertNull($row->plainKey());
    }

    public function test_seeder_does_not_override_admin_changes_or_add_a_second_default(): void
    {
        $custom = $this->provider(['name' => 'ارائه‌دهنده دلخواه', 'driver' => 'openai', 'is_default' => true]);

        $this->seed(AiProviderSeeder::class);

        $this->assertSame(2, AiProvider::query()->count());
        $this->assertSame([$custom->id], AiProvider::query()->where('is_default', true)->pluck('id')->all());

        AiProvider::query()->where('driver', 'deepseek')->firstOrFail()->update(['model' => 'deepseek-v4-pro', 'api_key' => 'sk-admin-set-1111', 'is_active' => true]);
        $this->seed(AiProviderSeeder::class);

        $row = AiProvider::query()->where('driver', 'deepseek')->firstOrFail();
        $this->assertSame(['deepseek-v4-pro', true, 'sk-admin-set-1111'], [$row->model, $row->is_active, $row->plainKey()]);
    }

    public function test_full_seed_survives_an_admin_edited_page_slug(): void
    {
        $this->seed(DatabaseSeeder::class);
        $page = Page::query()->where('slug_en', 'about-us')->firstOrFail();
        $page->setTranslation('slug', 'fa', 'درباره-تو');
        $page->save();

        $this->seed(DatabaseSeeder::class);

        $this->assertSame(1, Page::withTrashed()->where('slug_en', 'about-us')->count());
        $this->assertSame('درباره-تو', Page::query()->where('slug_en', 'about-us')->firstOrFail()->getTranslation('slug', 'fa'));
        $this->assertSame(1, AiProvider::query()->count());
    }
}
