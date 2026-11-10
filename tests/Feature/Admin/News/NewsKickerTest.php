<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Models\News;
use App\Models\Revision;
use App\Services\News\RevisionRecorder;
use App\Services\News\RevisionRestorer;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** روتیتر اختیاری خبر: فرم پنل، نمایش در سایت، کارت، اسکیما و تاریخچه */
class NewsKickerTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    private function published(array $overrides = []): News
    {
        $news = $this->makeNews($this->makePanelUser('reporter'), NewsStatus::Draft, $overrides + ['published_at' => now()->subHour()]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    public function test_form_saves_both_kickers_cleans_them_and_allows_clearing(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'kicker' => ['fa' => '<b>گزارش</b> ویژه', 'en' => 'Special report'],
                'title' => ['fa' => 'خبر با روتیتر', 'en' => 'English title'],
                'body' => ['fa' => '<p>الف</p>', 'en' => '<p>b</p>'],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        // تگ پاک می‌شود (متن ساده)
        $this->assertEquals(['fa' => 'گزارش ویژه', 'en' => 'Special report'], $news->getTranslations('kicker'));

        // خالی کردن روتیتر از فرم ویرایش
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertFormSet(['kicker.fa' => 'گزارش ویژه', 'kicker.en' => 'Special report'])
            ->fillForm(['kicker' => ['fa' => '', 'en' => '']])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame([], $news->fresh()?->getTranslations('kicker'));
    }

    public function test_news_without_kicker_still_saves_and_kicker_is_optional(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([], News::query()->firstOrFail()->getTranslations('kicker'));
    }

    public function test_article_page_card_and_schema_carry_the_kicker(): void
    {
        $news = $this->published(['kicker' => ['fa' => 'گزارش ویژه', 'en' => 'Special report']]);
        $plain = $this->published(['title' => ['fa' => 'بی‌روتیتر', 'en' => null], 'slug' => ['fa' => 'bi-rootitr', 'en' => null]]);
        Cache::flush();

        $response = $this->get($news->publicPath())->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('article.kicker', 'گزارش ویژه'));

        preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', (string) $response->getContent(), $matches);
        $article = collect($matches[1])->map(fn (string $json): array => json_decode($json, true))->firstWhere('@type', 'NewsArticle');
        $this->assertSame('گزارش ویژه', $article['alternativeHeadline']);

        $this->get($plain->publicPath())->assertInertia(fn (Assert $page) => $page->where('article.kicker', ''));
        $noKicker = collect(json_decode((string) preg_replace('#.*?<script type="application/ld\+json">(.*?)</script>.*#s', '$1', (string) $this->get($plain->publicPath())->getContent()), true));
        $this->assertArrayNotHasKey('alternativeHeadline', $noKicker->all());

        // کارت (صفحه‌ی اصلی و فهرست‌ها) روتیتر را دارد
        $this->get('/')->assertInertia(function (Assert $page) use ($news): void {
            $cards = collect($page->toArray()['props']['latest'] ?? [])
                ->merge(collect($page->toArray()['props']['category_blocks'] ?? [])->flatMap(fn (array $block): array => [$block['top'], ...$block['items']]));
            $this->assertSame('گزارش ویژه', $cards->firstWhere('id', $news->id)['kicker'] ?? null);
        });

        // نسخه‌ی انگلیسی روتیتر انگلیسی را نشان می‌دهد
        $news->forceFill(['en_enabled' => true])->saveQuietly();
        $news->setTranslation('title', 'en', 'English title')->setTranslation('body', 'en', '<p>English</p>')->setTranslation('slug', 'en', 'english-title')->saveQuietly();
        Cache::flush();
        $this->get('/en'.$news->publicPath('en'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('article.kicker', 'Special report'));
    }

    public function test_history_records_kicker_and_old_revisions_without_it_do_not_wipe_it(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->published();
        $news->setTranslation('kicker', 'fa', 'روتیتر فعلی')->save();

        $latest = Revision::query()->where('news_id', $news->id)->latest('id')->firstOrFail();
        $this->assertSame(['fa' => 'روتیتر فعلی'], $latest->data['kicker']);
        $this->assertContains('kicker', $latest->data[RevisionRecorder::CHANGED_KEY]);

        // نسخه‌ی قدیمی (پیش از وجود روتیتر) بدون کلید kicker
        $snapshot = app(RevisionRecorder::class)->snapshot($news);
        unset($snapshot['kicker']);
        $snapshot['title'] = ['fa' => 'تیتر نسخه قدیمی'];
        $old = Revision::create(['news_id' => $news->id, 'user_id' => null, 'data' => $snapshot + [RevisionRecorder::CHANGED_KEY => []]]);

        app(RevisionRestorer::class)->restore($old, $editor);

        $fresh = $news->fresh();
        $this->assertSame('تیتر نسخه قدیمی', $fresh?->getTranslation('title', 'fa'));
        $this->assertSame('روتیتر فعلی', $fresh?->getTranslation('kicker', 'fa'));

        // نسخه‌ای که روتیتر دارد آن را برمی‌گرداند
        $withKicker = Revision::create(['news_id' => $news->id, 'user_id' => null, 'data' => ['kicker' => ['fa' => 'روتیتر قدیمی']] + $snapshot + [RevisionRecorder::CHANGED_KEY => []]]);
        app(RevisionRestorer::class)->restore($withKicker, $editor);
        $this->assertSame('روتیتر قدیمی', $news->fresh()?->getTranslation('kicker', 'fa'));
    }
}
