<?php

namespace Tests\Feature\Admin\News;

use App\Filament\Resources\News\Pages\CreateNews;
use App\Models\News;
use App\Services\News\NewsFormData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** پاک‌سازی بدنه و لید خبر هنگام ذخیره، هم از فرم پنل و هم از هر مسیر دیگر (مدل) */
class NewsContentSanitizingTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const DIRTY_BODY = '<p onclick="x()">متن</p><script>alert(1)</script><img src="x" onerror="alert(2)">'
        .'<iframe src="https://evil.test"></iframe><style>p{}</style><a href="javascript:alert(3)">j</a>'
        .'<img src="data:image/png;base64,AAAA"><a href="https://evil.test" target="_blank">e</a>';

    private const DIRTY_LEAD = 'لید <script>alert(1)</script><b onclick="x()">مهم</b> <img src=x onerror=alert(2)>';

    /** @var list<string> */
    private const FORBIDDEN = ['<script', 'alert(', 'onerror', 'onclick', '<iframe', '<style', 'javascript:', 'data:', 'evil.test/x'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_form_save_sanitizes_body_and_lead_in_both_languages(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'title' => ['fa' => 'تیتر', 'en' => 'Title'],
                'lead' => ['fa' => self::DIRTY_LEAD, 'en' => self::DIRTY_LEAD],
                'body' => ['fa' => self::DIRTY_BODY, 'en' => self::DIRTY_BODY],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();

        foreach (['fa', 'en'] as $locale) {
            $body = $news->getTranslation('body', $locale);
            $lead = $news->getTranslation('lead', $locale);

            foreach (self::FORBIDDEN as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $body, "{$locale}: {$forbidden} در متن");
                $this->assertStringNotContainsString($forbidden, $lead, "{$locale}: {$forbidden} در لید");
            }
            $this->assertStringContainsString('<p>متن</p>', $body);
            $this->assertStringContainsString('rel="noopener nofollow"', $body);
            // لید متن ساده است: هیچ تگی نمی‌ماند ولی متن عادی می‌ماند
            $this->assertSame('لید مهم', $lead);
        }
    }

    public function test_body_that_is_only_dangerous_markup_is_treated_as_empty(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor);

        // مستقیم از سرویس فرم (ویرایشگر خودش چنین ورودی را نمی‌پذیرد): بدنه‌ای که پس از پاک‌سازی خالی می‌شود، متن حساب نمی‌شود
        app(NewsFormData::class)->save($news, $this->formData($news->category()->firstOrFail(), [
            'title' => ['fa' => 'تیتر', 'en' => 'Title'],
            'body' => ['fa' => '<script>alert(1)</script>', 'en' => '<iframe src="x"></iframe>'],
        ]), $editor);

        $fresh = $news->fresh();
        $this->assertSame([], $fresh?->getTranslations('body'));
    }

    public function test_model_sanitizes_every_save_path_even_outside_the_panel(): void
    {
        $author = $this->makePanelUser('editor');

        // مسیرهایی مثل خط تولید خودکار یا seeder مستقیم از مدل می‌نویسند
        $created = $this->makeNews($author, overrides: ['body' => ['fa' => self::DIRTY_BODY], 'lead' => ['fa' => self::DIRTY_LEAD]]);

        $updated = $this->makeNews($author);
        $updated->body = ['fa' => self::DIRTY_BODY];
        $updated->setTranslation('lead', 'fa', self::DIRTY_LEAD);
        $updated->save();

        foreach ([$created->fresh(), $updated->fresh()] as $news) {
            $this->assertInstanceOf(News::class, $news);
            foreach (self::FORBIDDEN as $forbidden) {
                $this->assertStringNotContainsString($forbidden, $news->getTranslation('body', 'fa'));
                $this->assertStringNotContainsString($forbidden, $news->getTranslation('lead', 'fa'));
            }
            $this->assertSame('لید مهم', $news->getTranslation('lead', 'fa'));
        }
    }

    public function test_translatable_behavior_is_unchanged_for_other_fields(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), overrides: ['title' => ['fa' => 'تیتر <b>خام</b>', 'en' => 'T']]);

        // فقط body و lead پاک‌سازی می‌شوند؛ بقیه فیلدها دست‌نخورده می‌مانند (نمایش با escape انجام می‌شود)
        $this->assertSame('تیتر <b>خام</b>', $news->fresh()?->getTranslation('title', 'fa'));
        $this->assertEqualsCanonicalizing(['fa', 'en'], array_keys($news->fresh()?->getTranslations('body') ?? []));
    }
}
