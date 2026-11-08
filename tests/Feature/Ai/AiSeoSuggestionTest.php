<?php

namespace Tests\Feature\Ai;

use App\Filament\Resources\News\Pages\CreateNews;
use App\Models\AiJob;
use App\Models\Tag;
use App\Services\Ai\Pipeline\SeoSuggester;
use App\Services\SettingService;
use AvaAi\App;
use AvaAi\Config;
use AvaAi\Processor;
use AvaAi\Providers\ProviderException;
use AvaAi\Store;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Livewire;
use RuntimeException;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** پیشنهاد سئو با هوش مصنوعی در فرم خبر: فقط پیشنهاد، پذیرش جدا برای هر مورد، سقف هزینه و قطع سرویس */
class AiSeoSuggestionTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const SECRET = 'seo-suggest-shared-secret-1234567';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        RateLimiter::clear('seo-suggest:1');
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

    /** @return array<string, mixed> */
    private function source(): array
    {
        return ['title' => 'مجلس طرح مالیاتی را بررسی کرد', 'lead' => 'لید', 'body' => '<p>متن کامل خبر درباره‌ی طرح مالیاتی مجلس.</p>', 'tags' => []];
    }

    public function test_suggester_returns_all_six_items_and_records_a_costed_seo_job(): void
    {
        $result = app(SeoSuggester::class)->suggest($this->source(), 'fa');

        foreach (SeoSuggester::FIELDS as $field) {
            $this->assertArrayHasKey($field, $result);
        }
        $this->assertNotSame('', $result['seo_title']);
        $this->assertNotEmpty($result['tags']);

        $job = AiJob::query()->latest('id')->firstOrFail();
        $this->assertSame('seo', $job->type->value);
        $this->assertSame('completed', $job->status->value);
    }

    public function test_suggester_rejects_empty_article_and_unconfigured_service_with_persian_messages(): void
    {
        try {
            app(SeoSuggester::class)->suggest(['title' => '', 'body' => ''], 'fa');
            $this->fail('باید خطا بدهد');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('تیتر و متن', $exception->getMessage());
        }

        config(['automation.ai.url' => '', 'automation.ai.secret' => '']);
        $this->expectExceptionMessage('تنظیم نشده');
        app(SeoSuggester::class)->suggest($this->source(), 'fa');
    }

    public function test_suggester_respects_the_daily_budget_cap(): void
    {
        app(SettingService::class)->set('ai_daily_budget_usd', '0');
        $before = AiJob::query()->count();

        try {
            app(SeoSuggester::class)->suggest($this->source(), 'fa');
            $this->fail('باید خطا بدهد');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('سقف هزینه', $exception->getMessage());
        }
        $this->assertSame($before, AiJob::query()->count());
    }

    public function test_service_down_gives_persian_message(): void
    {
        app()->forgetInstance(Factory::class);
        Http::clearResolvedInstances();
        Http::fake(fn () => throw new ConnectionException('down'));

        $this->expectException(RuntimeException::class);
        app(SeoSuggester::class)->suggest($this->source(), 'fa');
    }

    public function test_service_parser_keeps_only_the_seo_keys_and_strips_tags(): void
    {
        $parsed = (new Processor)->parseSeo('```json'."\n".'{"seo_title":"<b>عنوان</b>","seo_description":"توضیح","focus_keyword":"کلید","slug":"a-b","tags":["الف","<i>ب</i>","","ج","د","ه","و"],"image_alt":"","evil":"x"}'."\n".'```');

        $this->assertSame('عنوان', $parsed['seo_title']);
        $this->assertCount(5, $parsed['tags']);
        $this->assertSame('ب', $parsed['tags'][1]);
        $this->assertArrayNotHasKey('evil', $parsed);

        $this->expectException(ProviderException::class);
        (new Processor)->parseSeo('{"tags":[]}');
    }

    public function test_news_form_button_applies_only_the_ticked_items(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm([
                'title.fa' => 'مجلس طرح مالیاتی را بررسی کرد',
                'body.fa' => '<p>متن کامل خبر درباره‌ی طرح مالیاتی مجلس.</p>',
                'seo_title.fa' => 'عنوان دستی من',
                'seo_description.fa' => 'توضیح دستی من',
            ])
            ->callAction(TestAction::make('suggestSeo_fa')->schemaComponent('seoSuggest_fa'), ['accept' => ['focus_keyword', 'tags']])
            ->assertHasNoFormErrors()
            ->assertNotSet('data.focus_keyword.fa', null)
            ->assertNotSet('data.focus_keyword.fa', '')
            ->assertSet('data.seo_title.fa', 'عنوان دستی من')
            ->assertSet('data.seo_description.fa', 'توضیح دستی من');

        $this->assertTrue(Tag::query()->where('name->fa', 'پیشنهادی')->exists());
    }
}
