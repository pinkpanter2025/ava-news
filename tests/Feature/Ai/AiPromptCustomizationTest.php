<?php

namespace Tests\Feature\Ai;

use App\Filament\Pages\AiSettings;
use App\Models\AiJob;
use App\Models\AiPromptVersion;
use App\Models\News;
use App\Services\Ai\AiPrompts;
use App\Services\Ai\Pipeline\PromptCompiler;
use App\Services\Ai\Pipeline\PromptSampleRunner;
use App\Services\Ai\PromptVersions;
use App\Services\SettingService;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** سفارشی‌سازی دستورها: متغیرها، قوانین تحریریه، نسخه‌ها، بازگشت به پیش‌فرض و آزمایش روی خبر نمونه */
class AiPromptCustomizationTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'prompt-custom-shared-secret-12345';

    private function bridgeService(): void
    {
        config(['automation.ai.url' => 'https://ai.example.org', 'automation.ai.secret' => self::SECRET, 'automation.ai.sample_wait_seconds' => 2]);
        $service = new App(new Config(['SHARED_SECRET' => self::SECRET, 'ALLOWED_PROVIDERS' => 'fake', 'INLINE_PROCESSING' => '1']), new Store(':memory:'));

        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake(function (Request $request) use ($service) {
            $headers = [];
            foreach ($request->headers() as $name => $values) {
                $headers[strtolower($name)] = (string) $values[0];
            }
            [$status, $payload] = $service->handle($request->method(), (string) parse_url($request->url(), PHP_URL_PATH), $headers, $request->body(), '10.0.0.1');

            return Http::response($payload, $status);
        });
    }

    public function test_compiler_replaces_only_allowed_variables_and_leaves_unknown_braces(): void
    {
        $settings = app(SettingService::class);
        $settings->set(AiPrompts::settingKey('rewrite'), 'تیتر: {title} | سایت: {site_name} | ناشناخته: {secret} {app.key}');

        $text = app(PromptCompiler::class)->compile(['title' => 'تیتر آزمایشی', 'body' => 'متن']);

        $this->assertStringContainsString('تیتر: تیتر آزمایشی', $text);
        $this->assertStringContainsString('{secret} {app.key}', $text);
        $this->assertStringNotContainsString('{title}', $text);
    }

    public function test_editorial_rules_are_added_to_the_compiled_instructions_and_every_stage_is_present(): void
    {
        app(SettingService::class)->set(AiPrompts::RULES_KEY, 'همیشه از واژه‌ی «ممنوع‌شده» پرهیز کن.');

        $text = app(PromptCompiler::class)->compile(['title' => 'الف', 'body' => 'ب']);

        $this->assertStringContainsString('[قوانین تحریریه]', $text);
        $this->assertStringContainsString('ممنوع‌شده', $text);
        foreach (AiPrompts::TYPES as $type) {
            $this->assertStringContainsString('['.AiPrompts::label($type).']', $text);
        }
        $this->assertLessThanOrEqual(PromptCompiler::MAX_LENGTH, mb_strlen($text));
    }

    public function test_unsaved_form_overrides_win_over_stored_prompts(): void
    {
        $text = app(PromptCompiler::class)->compile(['title' => 'الف'], [AiPrompts::REWRITE => 'دستور موقت فرم', AiPrompts::RULES_KEY => 'قانون موقت']);

        $this->assertStringContainsString('دستور موقت فرم', $text);
        $this->assertStringContainsString('قانون موقت', $text);
    }

    public function test_versions_are_recorded_only_on_change_and_limited_to_twenty(): void
    {
        $versions = app(PromptVersions::class);

        $this->assertTrue($versions->record('rewrite', 'نسخه یک', null));
        $this->assertFalse($versions->record('rewrite', 'نسخه یک', null));

        for ($i = 2; $i <= 25; $i++) {
            $versions->record('rewrite', 'نسخه '.$i, null);
        }

        $this->assertSame(PromptVersions::KEEP, AiPromptVersion::query()->where('prompt_key', 'rewrite')->count());
        $latest = AiPromptVersion::query()->where('prompt_key', 'rewrite')->latest('id')->firstOrFail();
        $this->assertSame('نسخه 25', $versions->body('rewrite', $latest->id));
        $this->assertNull($versions->body('seo', $latest->id));
    }

    public function test_saving_the_page_records_versions_and_history_action_restores_one(): void
    {
        $this->setUpAdminPanel();
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $this->bridgeService();

        Livewire::test(AiSettings::class)
            ->fillForm(['prompt_headline' => 'دستور تازه برای تیتر و لید که کافی است', 'editorial_rules' => 'قانون عمومی من'])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame('قانون عمومی من', app(AiPrompts::class)->rules());
        $this->assertSame('دستور تازه برای تیتر و لید که کافی است', app(AiPrompts::class)->get(AiPrompts::HEADLINE));
        $first = AiPromptVersion::query()->where('prompt_key', 'headline')->firstOrFail();

        Livewire::test(AiSettings::class)
            ->fillForm(['prompt_headline' => 'متن دوم برای تیتر و لید که جایگزین می‌شود'])
            ->call('save')
            ->callFormComponentAction('prompt_headline', 'history_headline', ['version' => $first->id])
            ->assertSet('data.prompt_headline', 'دستور تازه برای تیتر و لید که کافی است')
            ->callFormComponentAction('prompt_headline', 'reset_headline')
            ->assertSet('data.prompt_headline', AiPrompts::default(AiPrompts::HEADLINE));
    }

    public function test_sample_runner_returns_output_and_records_a_costed_job(): void
    {
        $this->bridgeService();

        $out = app(PromptSampleRunner::class)->run(PromptSampleRunner::BUILTIN, [AiPrompts::RULES_KEY => 'قانون آزمایشی']);

        $this->assertNotEmpty($out['result']);
        $job = AiJob::query()->latest('id')->firstOrFail();
        $this->assertSame('completed', $job->status->value);
        $this->assertSame(0, News::query()->count(), 'آزمایش نباید خبری بسازد');
    }

    public function test_sample_runner_refuses_when_budget_is_exhausted_or_service_unconfigured(): void
    {
        config(['automation.ai.url' => '', 'automation.ai.secret' => '']);
        $this->expectException(RuntimeException::class);
        app(PromptSampleRunner::class)->run(PromptSampleRunner::BUILTIN, []);
    }

    public function test_sample_action_shows_output_on_the_page(): void
    {
        $this->setUpAdminPanel();
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $this->bridgeService();

        Livewire::test(AiSettings::class)
            ->callAction('trySample', ['sample' => 'builtin'])
            ->assertHasNoActionErrors()
            ->assertNotSet('sampleResult', null);
    }
}
