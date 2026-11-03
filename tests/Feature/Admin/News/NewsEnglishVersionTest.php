<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\CreateNews;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\Slider\Pages\ManageSliderItems;
use App\Models\News;
use App\Models\SliderItem;
use App\Services\News\NewsFormData;
use App\Services\News\NewsWorkflow;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** کلید «نسخه انگلیسی»، تاریخ انتشار گذشته و جستجوی تیتر در اسلایدر */
class NewsEnglishVersionTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_en_enabled_is_off_by_default_and_english_tab_is_optional(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertFalse(News::query()->firstOrFail()->en_enabled);
    }

    public function test_english_title_and_body_are_required_when_en_enabled_is_on(): void
    {
        $category = $this->makeCategory();
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, ['en_enabled' => true]))
            ->call('create')
            ->assertHasFormErrors(['title.en', 'body.en']);

        $this->assertSame(0, News::query()->count());

        Livewire::test(CreateNews::class)
            ->fillForm($this->formData($category, [
                'en_enabled' => true,
                'title' => ['fa' => 'خبر دوزبانه', 'en' => 'Bilingual news'],
                'body' => ['fa' => '<p>الف</p>', 'en' => '<p>b</p>'],
            ]))
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(News::query()->firstOrFail()->en_enabled);
    }

    public function test_server_side_rejects_en_enabled_without_english_text_even_if_the_form_rules_are_bypassed(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft);

        $this->expectException(ValidationException::class);

        app(NewsFormData::class)->save($news, [
            'title' => ['fa' => 'فقط فارسی', 'en' => null],
            'body' => ['fa' => '<p>الف</p>', 'en' => null],
            'category_id' => $news->category_id,
            'type' => 'text',
            'en_enabled' => true,
        ], $editor);
    }

    public function test_en_enabled_can_be_turned_off_again_and_keeps_the_english_text(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Draft, ['en_enabled' => true]);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['en_enabled' => false])
            ->call('save')
            ->assertHasNoFormErrors();

        $fresh = $news->fresh();
        $this->assertFalse($fresh?->en_enabled);
        $this->assertNotSame('', $fresh?->getTranslation('title', 'en', false));
    }

    // ---- تاریخ انتشار ----

    public function test_published_news_can_have_a_past_publish_date_but_not_a_future_one(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Published, ['published_at' => now()->subHour()]);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['published_at' => now()->subDays(10)->format('Y-m-d H:i:s')])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertTrue($news->fresh()?->published_at?->isPast());
        $this->assertSame(NewsStatus::Published, $news->fresh()?->status);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['published_at' => now()->addDay()->format('Y-m-d H:i:s')])
            ->call('save')
            ->assertHasFormErrors(['published_at']);
    }

    public function test_publishing_keeps_a_past_date_set_by_the_editor(): void
    {
        $editor = $this->makePanelUser('editor');
        $past = now()->subDays(3)->startOfMinute();
        $news = $this->makeNews($editor, NewsStatus::Draft, ['published_at' => $past]);

        app(NewsWorkflow::class)->publish($news, $editor);

        $this->assertSame(NewsStatus::Published, $news->fresh()?->status);
        $this->assertTrue($news->fresh()?->published_at?->equalTo($past));
    }

    public function test_scheduled_news_still_requires_a_future_date(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $news = $this->makeNews($editor, NewsStatus::Scheduled);

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['published_at' => now()->subDay()->format('Y-m-d H:i:s')])
            ->call('save')
            ->assertHasFormErrors(['published_at']);
    }

    // ---- اسلایدر ----

    public function test_slider_list_can_be_searched_by_news_title(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $first = $this->makeNews($editor, NewsStatus::Published, ['title' => ['fa' => 'زلزله در شمال', 'en' => 'North quake']]);
        $second = $this->makeNews($editor, NewsStatus::Published, ['title' => ['fa' => 'بورس امروز', 'en' => 'Market today']]);
        $firstSlide = SliderItem::create(['news_id' => $first->id, 'sort_order' => 1]);
        $secondSlide = SliderItem::create(['news_id' => $second->id, 'sort_order' => 2]);

        Livewire::test(ManageSliderItems::class)
            ->searchTable('زلزله')
            ->assertCanSeeTableRecords([$firstSlide])
            ->assertCanNotSeeTableRecords([$secondSlide])
            ->searchTable('Market')
            ->assertCanSeeTableRecords([$secondSlide])
            ->assertCanNotSeeTableRecords([$firstSlide]);
    }
}
