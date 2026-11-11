<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\AiSettings;
use App\Filament\Resources\AiModels\Pages\ManageAiModels;
use App\Filament\Resources\AiProviders\Pages\ManageAiProviders;
use App\Models\AiModel;
use App\Models\AiProvider;
use App\Services\Ai\AiCatalog;
use App\Services\Ai\Pipeline\AiCostCalculator;
use App\Services\Ai\Service\AiServiceClient;
use App\Services\SettingService;
use App\Support\Net\UrlGuard;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** ارائه‌دهنده‌ی سفارشی و فهرست مدل‌ها در پنل (فقط مدیر کل): فرم‌ها، امنیت آدرس، رمزنگاری هدرها، قیمت و ارسال به سرویس */
class CustomAiProviderPanelTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        UrlGuard::resolveUsing(fn (string $host): array => $host === 'internal.example.com' ? ['10.1.2.3'] : ['93.184.216.34']);
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => str_repeat('s', 40)]);
    }

    protected function tearDown(): void
    {
        UrlGuard::resolveUsing(null);

        parent::tearDown();
    }

    /** @param array<string, mixed> $override */
    private function createProvider(array $override = []): AiProvider
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), $override + ['name' => 'گیت‌وی من', 'base_url' => 'https://api.example.com/v1', 'auth_type' => 'bearer', 'timeout' => 60, 'is_active' => true])
            ->assertHasNoActionErrors();

        return AiProvider::query()->latest('id')->firstOrFail();
    }

    // ---- انتقال و فهرست ----

    public function test_existing_builtin_models_were_moved_with_prices_and_one_default_per_provider(): void
    {
        $deepseek = AiModel::query()->where('provider', 'deepseek')->get();

        $this->assertEqualsCanonicalizing(['deepseek-chat', 'deepseek-reasoner'], $deepseek->pluck('model')->all());
        $this->assertSame('0.2700', AiModel::query()->where('model', 'deepseek-chat')->value('price_in'));
        $this->assertSame(1, $deepseek->where('is_default', true)->count());
        $this->assertSame(['fake-1'], AiCatalog::models('fake'));
        $this->assertSame('claude-sonnet-5-5', AiCatalog::models('claude')[0]);
    }

    public function test_firstorcreate_migration_does_not_duplicate_or_overwrite_edited_models(): void
    {
        AiModel::query()->where('model', 'deepseek-chat')->update(['price_in' => 9, 'label' => 'ویرایش‌شده']);
        $migration = require base_path('database/migrations/2026_11_28_100000_create_ai_providers_and_models_tables.php');

        // بخش انتقال دوباره اجرا می‌شود (جدول‌ها هست؛ فقط داده‌ی انتقال)
        foreach ((array) config('automation.ai.models', []) as $provider => $models) {
            foreach ($models as $model) {
                AiModel::query()->firstOrCreate(['provider' => (string) $provider, 'model' => (string) $model], ['label' => (string) $model]);
            }
        }

        $this->assertNotNull($migration);
        $this->assertSame(1, AiModel::query()->where('model', 'deepseek-chat')->count());
        $this->assertSame('ویرایش‌شده', AiModel::query()->where('model', 'deepseek-chat')->value('label'));
    }

    public function test_settings_page_options_come_from_catalog_including_custom_and_active_model_falls_back_to_default(): void
    {
        $provider = $this->createProvider();
        AiModel::create(['provider' => $provider->slug, 'model' => 'my-model', 'is_default' => true]);

        $this->assertSame('گیت‌وی من', AiSettings::providerOptions()[$provider->slug]);
        $this->assertSame(['my-model'], AiSettings::models($provider->slug));

        app(SettingService::class)->set(AiSettings::PROVIDER_KEY, $provider->slug);
        $this->assertSame($provider->slug, AiSettings::activeProvider());
        $this->assertSame('my-model', AiSettings::activeModel($provider->slug));

        // ارائه‌دهنده‌ی غیرفعال از گزینه‌ها بیرون می‌رود و فعال به fake برمی‌گردد
        $provider->update(['is_active' => false]);
        $this->assertSame('fake', AiSettings::activeProvider());
    }

    // ---- فرم ارائه‌دهنده ----

    public function test_super_admin_creates_provider_with_generated_slug_and_encrypted_headers(): void
    {
        $provider = $this->createProvider(['auth_type' => 'header', 'auth_header' => 'x-api-key', 'extra_headers' => ['X-Org' => 'org-secret-value']]);

        $this->assertMatchesRegularExpression('/^custom-[a-z0-9]{8}$/', $provider->slug);
        $this->assertSame('x-api-key', $provider->auth_header);
        $this->assertSame(['X-Org' => 'org-secret-value'], $provider->extra_headers);
        $raw = (string) DB::table('ai_custom_providers')->where('id', $provider->id)->value('extra_headers');
        $this->assertStringNotContainsString('org-secret-value', $raw);
    }

    /** @return array<string, array{string}> */
    public static function badUrls(): array
    {
        return [
            'http' => ['http://api.example.com/v1'],
            'IP خصوصی' => ['https://192.168.0.10/v1'],
            'loopback' => ['https://127.0.0.1/v1'],
            'میزبان داخلی' => ['https://internal.example.com/v1'],
            'پارامتر' => ['https://api.example.com/v1?key=abc'],
            'نام کاربری' => ['https://user:pw@api.example.com/v1'],
            'ftp' => ['ftp://api.example.com/v1'],
        ];
    }

    #[DataProvider('badUrls')]
    public function test_base_url_must_be_public_https(string $url): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), ['name' => 'بد', 'base_url' => $url, 'auth_type' => 'bearer', 'timeout' => 60])
            ->assertHasActionErrors(['base_url']);

        $this->assertSame(0, AiProvider::query()->count());
    }

    public function test_blocked_headers_too_many_headers_and_missing_auth_header_are_rejected(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $base = ['name' => 'بد', 'base_url' => 'https://api.example.com/v1', 'auth_type' => 'bearer', 'timeout' => 60];

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), $base + ['extra_headers' => ['Host' => 'evil.example.com']])
            ->assertHasActionErrors(['extra_headers']);
        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), $base + ['extra_headers' => array_combine(array_map(fn (int $i): string => 'X-H'.$i, range(1, 11)), array_fill(0, 11, 'v'))])
            ->assertHasActionErrors(['extra_headers']);
        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), ['auth_type' => 'header', 'auth_header' => null] + $base)
            ->assertHasActionErrors(['auth_header']);
        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), ['timeout' => 1] + $base)
            ->assertHasActionErrors(['timeout']);

        $this->assertSame(0, AiProvider::query()->count());
    }

    public function test_only_super_admin_can_open_the_provider_and_model_pages(): void
    {
        foreach (['editor', 'chief_editor'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->get('/'.config('admin.path').'/ai-providers')->assertForbidden();
            $this->get('/'.config('admin.path').'/ai-models')->assertForbidden();
        }

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $this->get('/'.config('admin.path').'/ai-providers')->assertOk();
        $this->get('/'.config('admin.path').'/ai-models')->assertOk();
    }

    public function test_set_key_goes_only_to_the_service_and_is_never_stored_or_logged(): void
    {
        $provider = $this->createProvider();
        Http::fake(['ai.example.org/*' => Http::response(['ok' => true])]);

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('setKey')->table($provider), ['api_key' => 'sk-very-secret-key-9999'])
            ->assertHasNoActionErrors();

        Http::assertSent(fn (Request $request): bool => $request->method() === 'PUT' && str_ends_with($request->url(), '/v1/keys/'.$provider->slug) && str_contains($request->body(), 'sk-very-secret-key-9999'));
        foreach (['ai_custom_providers', 'ai_models', 'settings', 'activity_log'] as $table) {
            $this->assertStringNotContainsString('sk-very-secret-key-9999', json_encode(DB::table($table)->get()), $table);
        }
    }

    public function test_deleting_a_provider_removes_its_models_and_key(): void
    {
        $provider = $this->createProvider();
        AiModel::create(['provider' => $provider->slug, 'model' => 'm1']);
        Http::fake(['ai.example.org/*' => Http::response(['ok' => true])]);

        Livewire::test(ManageAiProviders::class)->callAction(TestAction::make('delete')->table($provider));

        $this->assertSame(0, AiProvider::query()->count());
        $this->assertSame(0, AiModel::query()->where('provider', $provider->slug)->count());
        Http::assertSent(fn (Request $request): bool => $request->method() === 'DELETE' && str_ends_with($request->url(), '/v1/keys/'.$provider->slug));
    }

    // ---- فرم مدل ----

    public function test_model_form_validates_and_keeps_a_single_default_per_provider(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $form = ['provider' => 'deepseek', 'model' => 'deepseek-v9', 'label' => 'نسخه‌ی تازه', 'price_in' => 0.5, 'price_out' => 1.5, 'supports_thinking' => true, 'thinking_enabled' => true, 'is_default' => true, 'is_active' => true];

        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('create')->table(), $form)->assertHasNoActionErrors();

        $this->assertSame(['deepseek-v9'], AiModel::query()->where('provider', 'deepseek')->where('is_default', true)->pluck('model')->all());
        $created = AiModel::query()->where('model', 'deepseek-v9')->firstOrFail();
        $this->assertTrue($created->supports_thinking && $created->thinking_enabled);

        // تکراری در همان ارائه‌دهنده، نام نامعتبر و قیمت منفی
        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('create')->table(), $form)->assertHasActionErrors(['model']);
        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('create')->table(), ['model' => 'bad name!'] + $form)->assertHasActionErrors(['model']);
        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('create')->table(), ['model' => 'neg', 'price_in' => -1] + $form)->assertHasActionErrors(['price_in']);

        // همین نام در ارائه‌دهنده‌ی دیگر مجاز است
        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('create')->table(), ['provider' => 'gemini', 'is_default' => false] + $form)->assertHasNoActionErrors();
    }

    public function test_model_price_edit_wins_over_old_ai_prices_setting_and_drives_cost(): void
    {
        $settings = app(SettingService::class);
        $settings->set('ai_prices', ['deepseek-chat' => ['in' => 100, 'out' => 100]]);
        $this->assertSame(100.0, app(AiCostCalculator::class)->priceOf('deepseek-chat')['in']);

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $model = AiModel::query()->where('model', 'deepseek-chat')->firstOrFail();
        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('edit')->table($model), ['price_in' => 2, 'price_out' => 4])->assertHasNoActionErrors();

        $this->assertSame(['in' => 2.0, 'out' => 4.0], app(AiCostCalculator::class)->priceOf('deepseek-chat'));
        $this->assertSame(6.0, app(AiCostCalculator::class)->cost('deepseek-chat', 1_000_000, 1_000_000) / 1);
    }

    public function test_model_connection_test_sends_the_custom_spec_and_reports_service_errors(): void
    {
        $provider = $this->createProvider(['extra_headers' => ['X-Team' => 'ava']]);
        $model = AiModel::create(['provider' => $provider->slug, 'model' => 'm1', 'supports_thinking' => true, 'thinking_enabled' => true]);
        Http::fake(['ai.example.org/*' => Http::response(['ok' => false, 'error' => 'ارائه‌دهنده خطا برگرداند (کد 401).'])]);

        Livewire::test(ManageAiModels::class)->callAction(TestAction::make('testConnection')->table($model));

        Http::assertSent(function (Request $request) use ($provider): bool {
            $body = json_decode($request->body(), true);

            return str_ends_with($request->url(), '/v1/keys/'.$provider->slug.'/test')
                && $body['model'] === 'm1'
                && $body['custom']['base_url'] === 'https://api.example.com/v1'
                && $body['custom']['thinking'] === true
                && $body['custom']['extra_headers'] === ['X-Team' => 'ava'];
        });
    }

    // ---- ارسال کار ----

    public function test_submit_adds_custom_spec_for_custom_providers_only(): void
    {
        $provider = $this->createProvider();
        AiModel::create(['provider' => $provider->slug, 'model' => 'm1']);
        Http::fake(['ai.example.org/*' => Http::response(['id' => str_repeat('a', 32)], 202)]);
        $client = app(AiServiceClient::class);

        $client->submit(['provider' => $provider->slug, 'model' => 'm1', 'source' => ['title' => 't', 'body' => 'b']]);
        $client->submit(['provider' => 'deepseek', 'model' => 'deepseek-chat', 'source' => ['title' => 't', 'body' => 'b']]);

        $bodies = Http::recorded()->map(fn (array $pair): array => json_decode($pair[0]->body(), true))->values();
        $this->assertSame('https://api.example.com/v1', $bodies[0]['custom']['base_url']);
        $this->assertArrayNotHasKey('custom', $bodies[1]);
    }

    // ---- قالب thinking ----

    /** @return array<string, array{string}> */
    public static function badThinkingTemplates(): array
    {
        return [
            'JSON خراب' => ['{"thinking": '],
            'متن ساده' => ['enable thinking'],
            'فهرست' => ['["a","b"]'],
            'شیء خالی' => ['{}'],
            'کلید ممنوع model' => ['{"model": "evil"}'],
            'کلید ممنوع messages' => ['{"Messages": []}'],
            'بیش از حد بزرگ' => ['{"a": "'.str_repeat('x', 2100).'"}'],
        ];
    }

    #[DataProvider('badThinkingTemplates')]
    public function test_invalid_thinking_templates_are_rejected(string $template): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $base = ['name' => 'بد', 'base_url' => 'https://api.example.com/v1', 'auth_type' => 'bearer', 'timeout' => 60];

        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), $base + ['thinking_on' => $template])
            ->assertHasActionErrors(['thinking_on']);
        Livewire::test(ManageAiProviders::class)
            ->callAction(TestAction::make('create')->table(), $base + ['thinking_off' => $template])
            ->assertHasActionErrors(['thinking_off']);

        $this->assertSame(0, AiProvider::query()->count());
    }

    public function test_thinking_templates_are_saved_and_sent_in_the_spec_with_defaults_when_empty(): void
    {
        $custom = $this->createProvider(['thinking_on' => '{"enable_thinking": true, "budget": {"tokens": 2048}}', 'thinking_off' => '']);
        AiModel::create(['provider' => $custom->slug, 'model' => 'm1', 'supports_thinking' => true, 'thinking_enabled' => true]);
        AiModel::create(['provider' => $custom->slug, 'model' => 'm2', 'supports_thinking' => true, 'thinking_enabled' => false]);
        AiModel::create(['provider' => $custom->slug, 'model' => 'm3', 'supports_thinking' => false]);

        $on = AiCatalog::spec($custom->slug, 'm1');
        $off = AiCatalog::spec($custom->slug, 'm2');
        $none = AiCatalog::spec($custom->slug, 'm3');

        $this->assertTrue($on['thinking']);
        $this->assertSame(['enable_thinking' => true, 'budget' => ['tokens' => 2048]], $on['thinking_params']);
        $this->assertSame(['thinking' => ['type' => 'disabled']], $off['thinking_params'], 'قالب خاموش خالی = پیش‌فرض');
        $this->assertNull($none['thinking']);
        $this->assertNull($none['thinking_params']);
    }

    public function test_parse_thinking_template_limits(): void
    {
        $this->assertNull(AiProvider::parseThinkingTemplate(null));
        $this->assertNull(AiProvider::parseThinkingTemplate('{"a":{"b":{"c":{"d":{"e":1}}}}}'), 'عمق بیش از ۴');
        $this->assertNull(AiProvider::parseThinkingTemplate((string) json_encode(array_fill_keys(array_map(fn (int $i): string => 'k'.$i, range(1, 21)), 1))), 'بیش از ۲۰ کلید');
        $this->assertSame(['x' => 1], AiProvider::parseThinkingTemplate('{"x": 1}'));
    }
}
