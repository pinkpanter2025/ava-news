<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Models\News;
use App\Models\Tag;
use App\Services\News\CategoryOptions;
use App\Services\News\TagService;
use App\Services\SettingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** فرم خبر: نامک، زمان مطالعه، دوزبانه بودن، خبر فوری و فیلدهای ممنوع برای خبرنگار */
class NewsFormTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_persian_slug_is_generated_from_title_and_normalized(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        // «ي» و «ك» عربی، نیم‌فاصله، فاصله و علائم نگارشی
        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['title' => ['fa' => 'آتش‌سوزي بزرگ، در بازار كاشان!؟', 'en' => null]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $this->assertSame('آتش-سوزی-بزرگ-در-بازار-کاشان', $news->getTranslation('slug', 'fa'));
        $this->assertSame(NewsStatus::Draft, $news->status);
    }

    public function test_english_slug_and_fields_exist_only_when_english_title_exists(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['title' => ['fa' => 'خبر اول', 'en' => 'Big Fire In The Bazaar!'], 'body' => ['fa' => '<p>الف</p>', 'en' => '<p>b</p>']]))
            ->call('create')
            ->assertHasNoFormErrors();

        $first = News::query()->firstOrFail();
        $this->assertSame('big-fire-in-the-bazaar', $first->getTranslation('slug', 'en'));
        $this->assertSame('<p>b</p>', $first->getTranslation('body', 'en'));

        // بدون تیتر انگلیسی: هیچ نامک یا متن انگلیسی ذخیره نمی‌شود و ستون مجازی slug_en خالی (NULL) می‌ماند
        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['title' => ['fa' => 'خبر دوم', 'en' => null]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $second = News::query()->where('slug_fa', 'خبر-دوم')->firstOrFail();
        $this->assertSame([], array_diff_key($second->getTranslations('slug'), ['fa' => 1]));
        $this->assertNull($second->slug_en);
    }

    public function test_english_content_without_english_title_is_a_validation_error(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['body' => ['fa' => '<p>الف</p>', 'en' => '<p>english only</p>']]))
            ->call('create')
            ->assertHasFormErrors(['title.en' => 'required']);
    }

    public function test_duplicate_titles_get_numeric_suffix_even_when_slug_belongs_to_trashed_news(): void
    {
        $category = $this->makeCategory();
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        foreach (range(1, 2) as $_) {
            Livewire::test(CreateNews::class)
                ->fillForm($this->formData($category, ['title' => ['fa' => 'تیتر تکراری', 'en' => null]]))
                ->call('create')
                ->assertHasNoFormErrors();
        }

        // ردیف حذف نرم هم نامک را اشغال می‌کند
        News::query()->where('slug_fa', 'تیتر-تکراری-2')->firstOrFail()->delete();

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['title' => ['fa' => 'تیتر تکراری', 'en' => null]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $slugs = News::withTrashed()->orderBy('id')->pluck('slug_fa')->all();
        $this->assertSame(['تیتر-تکراری', 'تیتر-تکراری-2', 'تیتر-تکراری-3'], $slugs);
    }

    public function test_manual_duplicate_slug_shows_clear_persian_error(): void
    {
        $category = $this->makeCategory();
        $editor = $this->makePanelUser('editor');
        $this->makeNews($editor, NewsStatus::Draft, ['slug' => ['fa' => 'گرفته-شده']]);
        $this->actingAs($editor, 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['slug' => ['fa' => 'گرفته شده', 'en' => null]]))
            ->call('create')
            ->assertHasFormErrors(['slug.fa'])
            ->assertSee('این نامک قبلاً استفاده شده است');
    }

    public function test_reading_time_is_calculated_from_body_without_tags(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $words = implode(' ', array_fill(0, 450, 'کلمه'));

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['body' => ['fa' => "<p>{$words}</p><p><strong>تمام</strong></p>", 'en' => null]]))
            ->call('create')
            ->assertHasNoFormErrors();

        // ۴۵۱ کلمه / ۲۰۰ = ۲.۲۵ → ۳ دقیقه
        $this->assertSame(3, News::query()->firstOrFail()->reading_time);

        $short = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft, ['body' => ['fa' => '<p>خیلی کوتاه</p>']]);
        $this->assertSame(1, $short->reading_time);
    }

    public function test_breaking_until_is_calculated_from_setting_and_cleared_when_turned_off(): void
    {
        app(SettingService::class)->set('breaking_hours', 3);
        $category = $this->makeCategory();
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(10, 0));

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['is_breaking' => true]))
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $this->assertTrue($news->is_breaking);
        $this->assertEquals(now()->addHours(3)->timestamp, $news->breaking_until?->timestamp);

        // ذخیره دوباره بدون تغییر فوری، مهلت را تمدید نمی‌کند
        $this->travel(1)->hours();
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->call('save')->assertHasNoFormErrors();
        $this->assertEquals(now()->subHour()->addHours(3)->timestamp, $news->fresh()?->breaking_until?->timestamp);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['is_breaking' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $news->refresh();
        $this->assertFalse($news->is_breaking);
        $this->assertNull($news->breaking_until);
    }

    public function test_breaking_hours_defaults_to_six_when_setting_is_missing(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->travelTo(now()->setDate(2026, 11, 2)->setTime(10, 0));

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['is_breaking' => true]))
            ->call('create');

        $this->assertEquals(now()->addHours(6)->timestamp, News::query()->firstOrFail()->breaking_until?->timestamp);
    }

    public function test_reporter_cannot_make_news_breaking_or_change_author_or_status_even_with_tampering(): void
    {
        $category = $this->makeCategory();
        $reporter = $this->makePanelUser('reporter');
        $other = $this->makePanelUser('editor');
        $this->actingAs($reporter, 'admin');

        // فیلدهای ممنوع در فرم خبرنگار وجود ندارند؛ مقدار دستکاری‌شده در درخواست Livewire نادیده گرفته می‌شود
        Livewire::test(CreateNews::class)
            ->assertFormFieldIsHidden('is_breaking')
            ->assertFormFieldIsHidden('author_id')
            ->assertFormFieldIsHidden('published_at')
            ->fillForm($this->formData($category, ['is_breaking' => true, 'author_id' => $other->id, 'published_at' => now()->addDay()->toDateTimeString()]))
            ->set('data.status', 'published')
            ->call('create')
            ->assertHasNoFormErrors();

        $news = News::query()->firstOrFail();
        $this->assertFalse($news->is_breaking);
        $this->assertNull($news->breaking_until);
        $this->assertSame($reporter->id, $news->author_id);
        $this->assertSame(NewsStatus::Draft, $news->status);
        $this->assertNull($news->published_at);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->set('data.is_breaking', true)
            ->set('data.author_id', $other->id)
            ->set('data.status', 'published')
            ->call('save');

        $news->refresh();
        $this->assertFalse($news->is_breaking);
        $this->assertSame($reporter->id, $news->author_id);
        $this->assertSame(NewsStatus::Draft, $news->status);
    }

    public function test_editor_can_change_author_and_defaults_to_current_user(): void
    {
        $category = $this->makeCategory();
        $editor = $this->makePanelUser('editor');
        $reporter = $this->makePanelUser('reporter');
        $this->actingAs($editor, 'admin');

        Livewire::test(CreateNews::class)
            ->assertFormSet(['author_id' => $editor->id])
            ->fillForm($this->formData($category, ['author_id' => $reporter->id]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame($reporter->id, News::query()->firstOrFail()->author_id);
    }

    public function test_inactive_category_cannot_be_chosen(): void
    {
        $inactive = $this->makeCategory('غیرفعال', null, false);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($inactive))
            ->call('create')
            ->assertHasErrors(['data.category_id']);

        $this->assertSame(0, News::query()->count());
    }

    public function test_category_options_show_hierarchy_and_only_active(): void
    {
        $parent = $this->makeCategory('سیاسی');
        $this->makeCategory('داخلی', $parent->id);
        $this->makeCategory('بایگانی', null, false);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $options = app(CategoryOptions::class)->forSelect();

        $this->assertSame(['سیاسی', 'سیاسی / داخلی'], array_values($options));
    }

    public function test_new_tag_can_be_created_inline_with_unique_slug(): void
    {
        $category = $this->makeCategory();
        Tag::create(['name' => ['fa' => 'اقتصاد'], 'slug' => 'اقتصاد']);
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $tag = app(TagService::class)->create(['name' => ['fa' => 'اقتصاد ملی', 'en' => ''], 'slug' => 'اقتصاد']);

        $this->assertSame('اقتصاد-2', $tag->slug);
        $this->assertSame(['fa' => 'اقتصاد ملی'], $tag->getTranslations('name'));

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['tags' => [$tag->id]]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertSame([$tag->id], News::query()->firstOrFail()->tags()->pluck('tags.id')->all());
    }

    public function test_public_url_has_id_and_slug(): void
    {
        $news = $this->makeNews($this->makePanelUser('editor'), NewsStatus::Draft, ['slug' => ['fa' => 'خبر-تست', 'en' => 'test-news']]);

        $this->assertSame(url('/news/'.$news->id.'/'.rawurlencode('خبر-تست')), $news->publicUrl());
        $this->assertSame(url('/news/'.$news->id.'/test-news'), $news->publicUrl('en'));
    }

    public function test_seo_character_counter_is_shown(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm(['seo_title' => ['fa' => 'عنوان سئو']])
            ->assertSee('از ۶۰ نویسه توصیه‌شده')
            ->assertSee('از ۱۶۰ نویسه توصیه‌شده');
    }
}
