<?php

namespace Tests\Feature\Admin\Tools;

use App\Enums\NewsStatus;
use App\Filament\Pages\TextReplacement;
use App\Filament\Resources\ActivityLogs\Pages\ListActivityLogs;
use App\Models\Category;
use App\Models\Media;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Page;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\Redirect;
use App\Models\Revision;
use App\Models\Tag;
use App\Models\TextReplacementRun;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Cache\PageCache;
use App\Services\SettingService;
use App\Services\TextReplace\ReplaceCatalog;
use App\Services\TextReplace\TextReplaceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** ابزار «جایگزینی متن»: پیش‌نمایش، اجرا در صف (sync در تست)، سالم ماندن HTML، تاریخچه، نامک و برگرداندن */
class TextReplacementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
        $this->admin = $this->makePanelUser('super_admin');
        $this->actingAs($this->admin, 'admin');
    }

    private function service(): TextReplaceService
    {
        return app(TextReplaceService::class);
    }

    /** @param list<string> $scopes */
    private function replaceNow(string $find, string $replace, array $scopes = ['news'], array $options = [], array $excluded = []): TextReplacementRun
    {
        $run = $this->service()->start($find, $replace, $options + ['scopes' => $scopes], $excluded, $this->admin);

        return $run->fresh() ?? $run;
    }

    public function test_preview_lists_matches_per_section_with_before_and_after_and_skips_slugs_by_default(): void
    {
        $news = $this->makeNews($this->admin, overrides: [
            'title' => ['fa' => 'گزارش آوا از تهران', 'en' => 'Ava report'],
            'body' => ['fa' => '<p>آوا در <a href="https://ava.ir">آوا</a></p>', 'en' => '<p>x</p>'],
            'slug' => ['fa' => 'ava-tehran', 'en' => 'ava-report'],
        ]);
        app(SettingService::class)->set('footer_text', ['fa' => 'همه‌ی حقوق برای آوا', 'en' => '']);

        $preview = $this->service()->preview('آوا', 'نوا', ['scopes' => ['news', 'settings']]);

        $this->assertSame(3, $preview['total_items']);
        // تیتر ۱ + متن ۲ (متن لینک هم) + فوتر ۱
        $this->assertSame(4, $preview['total_occurrences']);
        $keys = array_column($preview['items'], 'key');
        $this->assertContains(ReplaceCatalog::itemKey('news', $news->id, 'title', 'fa'), $keys);
        $this->assertContains(ReplaceCatalog::itemKey('settings', 'footer_text', 'value', 'fa'), $keys);
        $this->assertNotContains(ReplaceCatalog::itemKey('news', $news->id, 'slug', 'en'), $keys);
        $title = collect($preview['items'])->firstWhere('field', 'تیتر');
        $this->assertSame('گزارش ⟦آوا⟧ از تهران', $title['before']);
        $this->assertSame('گزارش ⟦نوا⟧ از تهران', $title['after']);
    }

    public function test_run_changes_only_visible_text_records_history_and_refreshes_the_site(): void
    {
        $news = $this->makeNews($this->admin, NewsStatus::Published, [
            'title' => ['fa' => 'سفر به تهران', 'en' => 'Trip to Tehran'],
            'kicker' => ['fa' => 'ویژه تهران', 'en' => null],
            'lead' => ['fa' => 'لید تهران', 'en' => null],
            'body' => ['fa' => '<p class="tehran">شهر <a href="https://tehran.ir/tehran" class="tehran">تهران</a> <img src="/storage/tehran.webp" alt="تهران"></p>', 'en' => '<p>Tehran</p>'],
            'seo_description' => ['fa' => 'سئوی تهران', 'en' => null],
            'published_at' => now()->subHour(),
        ]);
        $revisionsBefore = Revision::query()->where('news_id', $news->id)->count();
        $pageCacheVersion = PageCache::version();
        $bodyBefore = $news->getTranslation('body', 'fa');

        $run = $this->replaceNow('تهران', 'اصفهان');

        $this->assertSame(TextReplacementRun::STATUS_DONE, $run->status);
        $news->refresh();
        $this->assertSame('سفر به اصفهان', $news->getTranslation('title', 'fa'));
        $this->assertSame('ویژه اصفهان', $news->getTranslation('kicker', 'fa'));
        $this->assertSame('لید اصفهان', $news->getTranslation('lead', 'fa'));
        $this->assertSame('سئوی اصفهان', $news->getTranslation('seo_description', 'fa'));
        // HTML بایت به بایت همان است و فقط متن قابل نمایش لینک عوض شده؛ آدرس لینک، آدرس و alt تصویر دست‌نخورده
        $body = $news->getTranslation('body', 'fa');
        $this->assertSame(str_replace('>تهران</a>', '>اصفهان</a>', $bodyBefore), $body);
        $this->assertStringContainsString('href="https://tehran.ir/tehran"', $body);
        $this->assertStringContainsString('src="/storage/tehran.webp" alt="تهران"', $body);
        // انگلیسی عوض نشد (حروف دیگر)
        $this->assertSame('Trip to Tehran', $news->getTranslation('title', 'en'));
        // یک نسخه‌ی تاریخچه برای همه‌ی فیلدهای این خبر
        $this->assertSame($revisionsBefore + 1, Revision::query()->where('news_id', $news->id)->count());
        $this->assertSame(5, $run->changed);
        $this->assertNotSame($pageCacheVersion, PageCache::version());
        $this->assertDatabaseHas('activity_log', ['log_name' => 'text_replace', 'event' => 'text_replaced', 'subject_id' => $run->id, 'causer_id' => $this->admin->id]);
        // نمایه‌ی جستجو (درایور database روی همین ستون‌ها) و صفحه‌ی خبر متن تازه را دارند
        $this->get($news->publicPath())->assertOk()->assertSee('سفر به اصفهان');
    }

    public function test_every_scope_is_covered_and_unchecked_items_stay_untouched(): void
    {
        $news = $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'خبر آلفا', 'en' => null], 'lead' => ['fa' => 'لید آلفا', 'en' => null]]);
        $page = Page::query()->create(['title' => ['fa' => 'درباره آلفا'], 'body' => ['fa' => '<p>آلفا</p>'], 'slug' => ['fa' => 'about-alpha'], 'is_active' => true]);
        $category = Category::query()->firstOrFail();
        $category->setTranslation('name', 'fa', 'دسته آلفا')->save();
        $tag = Tag::query()->create(['name' => ['fa' => 'برچسب آلفا'], 'slug' => 'tag-alpha']);
        $menu = Menu::query()->firstOrCreate(['location' => 'header'], ['title' => ['fa' => 'سربرگ']]);
        $item = MenuItem::query()->create(['menu_id' => $menu->id, 'title' => ['fa' => 'منوی آلفا'], 'url' => '/x', 'sort_order' => 1, 'is_active' => true]);
        $media = Media::query()->firstOrFail();
        $media->setTranslation('alt', 'fa', 'عکس آلفا')->save();
        $poll = Poll::query()->create(['question' => ['fa' => 'آلفا خوب است؟'], 'is_active' => true]);
        $option = PollOption::query()->create(['poll_id' => $poll->id, 'title' => ['fa' => 'آلفا'], 'sort_order' => 1]);
        app(SettingService::class)->set('short_intro', ['fa' => 'معرفی آلفا', 'en' => 'Intro']);

        $run = $this->replaceNow('آلفا', 'بتا', array_keys(ReplaceCatalog::SCOPES), excluded: [ReplaceCatalog::itemKey('news', $news->id, 'lead', 'fa')]);

        $this->assertSame('خبر بتا', $news->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame('لید آلفا', $news->fresh()?->getTranslation('lead', 'fa'));
        $this->assertSame('درباره بتا', $page->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame('<p>بتا</p>', $page->fresh()?->getTranslation('body', 'fa'));
        $this->assertSame('about-alpha', $page->fresh()?->getTranslation('slug', 'fa'));
        $this->assertSame('دسته بتا', $category->fresh()?->getTranslation('name', 'fa'));
        $this->assertSame('برچسب بتا', $tag->fresh()?->getTranslation('name', 'fa'));
        $this->assertSame('منوی بتا', $item->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame('عکس بتا', $media->fresh()?->getTranslation('alt', 'fa'));
        $this->assertSame('بتا خوب است؟', $poll->fresh()?->getTranslation('question', 'fa'));
        $this->assertSame('بتا', $option->fresh()?->getTranslation('title', 'fa'));
        $this->assertEquals(['fa' => 'معرفی بتا', 'en' => 'Intro'], app(SettingService::class)->get('short_intro'));
        $this->assertSame(10, $run->changed);
    }

    public function test_slug_option_changes_slugs_with_301_redirects(): void
    {
        $news = $this->makeNews($this->admin, NewsStatus::Published, [
            'title' => ['fa' => 'خبر', 'en' => 'News'],
            'slug' => ['fa' => 'old-word-news', 'en' => 'old-word'],
            'published_at' => now()->subHour(),
        ]);
        $page = Page::query()->create(['title' => ['fa' => 'صفحه'], 'body' => ['fa' => '<p>x</p>'], 'slug' => ['fa' => 'old-word-page'], 'is_active' => true]);

        $this->replaceNow('old-word', 'new-word', ['news', 'pages'], ['slugs' => true]);

        $this->assertSame('new-word-news', $news->fresh()?->getTranslation('slug', 'fa'));
        $this->assertSame('new-word-page', $page->fresh()?->getTranslation('slug', 'fa'));
        $this->assertTrue(Redirect::query()->where('from_path', '/news/'.$news->id.'/old-word-news')->where('to_path', '/news/'.$news->id.'/new-word-news')->where('status_code', 301)->exists());
        $this->assertTrue(Redirect::query()->where('from_path', '/page/old-word-page')->where('to_path', '/page/new-word-page')->exists());
        $this->get('/page/old-word-page')->assertRedirect('/page/new-word-page');
    }

    public function test_revert_restores_text_but_never_overwrites_a_later_manual_edit(): void
    {
        $first = $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'گاما یک', 'en' => null], 'body' => ['fa' => '<p><a href="/gama">گاما</a></p>', 'en' => null]]);
        $second = $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'گاما دو', 'en' => null]]);
        $originalBody = $first->getTranslation('body', 'fa');

        $run = $this->replaceNow('گاما', 'دلتا');
        // ویرایش دستی بعد از اجرا
        $second->setTranslation('title', 'fa', 'تیتر دستی')->save();

        $result = $this->service()->revert($run, $this->admin);

        $this->assertSame(['reverted' => 2, 'skipped' => 1], $result);
        $this->assertSame('گاما یک', $first->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame($originalBody, $first->fresh()?->getTranslation('body', 'fa'));
        $this->assertSame('تیتر دستی', $second->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame(TextReplacementRun::STATUS_REVERTED, $run->fresh()?->status);
        $this->assertDatabaseHas('activity_log', ['event' => 'text_replace_reverted', 'subject_id' => $run->id]);

        // دوباره برگرداندن مجاز نیست
        $this->expectException(AdminActionException::class);
        $this->service()->revert($run->fresh() ?? $run, $this->admin);
    }

    public function test_invalid_input_and_a_second_concurrent_run_are_refused(): void
    {
        foreach ([['', 'x', ['news']], ['a', 'a', ['news']], ['a', 'b', []], ['a', 'b', ['unknown']]] as [$find, $replace, $scopes]) {
            try {
                $this->service()->preview($find, $replace, ['scopes' => $scopes]);
                $this->fail('باید رد می‌شد');
            } catch (AdminActionException) {
                $this->addToAssertionCount(1);
            }
        }

        TextReplacementRun::query()->create(['user_id' => $this->admin->id, 'find' => 'x', 'replace' => 'y', 'options' => [], 'status' => TextReplacementRun::STATUS_RUNNING]);
        $this->expectException(AdminActionException::class);
        $this->service()->start('a', 'b', ['scopes' => ['news']], [], $this->admin);
    }

    public function test_page_flow_preview_uncheck_execute_and_revert_from_page_and_activity_log(): void
    {
        $kept = $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'اپسیلون نگه‌دار', 'en' => null]]);
        $changed = $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'اپسیلون عوض', 'en' => null]]);
        $keptKey = ReplaceCatalog::itemKey('news', $kept->id, 'title', 'fa');

        $page = Livewire::test(TextReplacement::class)
            ->set('find', 'اپسیلون')
            ->set('replace', 'زتا')
            ->set('scopes', ['news'])
            ->call('runPreview')
            ->assertSee('۳) پیش‌نمایش', false)
            ->assertSee('نگه‌دار');
        $this->assertCount(2, $page->get('selected'));

        $page->set('selected', array_values(array_diff($page->get('selected'), [$keptKey])))
            ->call('execute')
            ->assertNotified('جایگزینی در صف قرار گرفت');

        $this->assertSame('اپسیلون نگه‌دار', $kept->fresh()?->getTranslation('title', 'fa'));
        $this->assertSame('زتا عوض', $changed->fresh()?->getTranslation('title', 'fa'));

        $run = TextReplacementRun::query()->sole();
        $activity = Activity::query()->where('event', 'text_replaced')->sole();
        Livewire::test(ListActivityLogs::class)
            ->assertTableActionVisible('revertTextReplacement', $activity)
            ->callTableAction('revertTextReplacement', $activity)
            ->assertNotified('جایگزینی برگردانده شد');
        $this->assertSame('اپسیلون عوض', $changed->fresh()?->getTranslation('title', 'fa'));

        // بعد از برگرداندن دیگر دکمه‌ای نیست
        Livewire::test(ListActivityLogs::class)->assertTableActionHidden('revertTextReplacement', $activity);
        Livewire::test(TextReplacement::class)->assertSee('برگردانده شد')->assertDontSee('برگرداندن این جایگزینی');
        $this->assertSame(TextReplacementRun::STATUS_REVERTED, $run->fresh()?->status);
    }

    public function test_changing_an_input_discards_the_preview(): void
    {
        $this->makeNews($this->admin, overrides: ['title' => ['fa' => 'کاپا', 'en' => null]]);

        Livewire::test(TextReplacement::class)
            ->set('find', 'کاپا')->set('replace', 'لامبدا')->call('runPreview')
            ->assertSet('preview.total_items', 1)
            ->set('replace', 'چیز دیگر')
            ->assertSet('preview', null)
            ->call('execute')
            ->assertNotified('اول پیش‌نمایش بگیرید');

        $this->assertSame(0, TextReplacementRun::query()->count());
    }

    public function test_only_super_admin_reaches_the_tool(): void
    {
        foreach (['chief_editor', 'editor', 'reporter'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertFalse(TextReplacement::canAccess(), $role);
        }

        $this->actingAs($this->admin, 'admin');
        $this->assertTrue(TextReplacement::canAccess());
    }
}
