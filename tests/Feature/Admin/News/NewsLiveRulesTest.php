<?php

namespace Tests\Feature\Admin\News;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\NewsResource;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\News\Pages\ListNews;
use App\Models\Media;
use App\Services\News\NewsWorkflow;
use App\Services\News\NewsWorkflowException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** قواعد خبر زنده: تصویر اصلی، تاریخ زمان‌بندی، مالکیت تصویر و متن جایگزین */
class NewsLiveRulesTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    // ---- حذف تصویر اصلی ----

    public function test_featured_image_cannot_be_removed_from_published_or_scheduled_news_in_the_form(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        foreach ([NewsStatus::Published, NewsStatus::Scheduled] as $status) {
            $news = $this->makeNews($editor, $status);
            $mediaId = $news->featured_media_id;

            Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
                ->fillForm(['featured_image' => null])
                ->call('save')
                ->assertHasErrors(['data.featured_image'])
                ->assertSee('قابل حذف نیست');

            $this->assertSame($mediaId, $news->fresh()?->featured_media_id);
        }
    }

    public function test_featured_image_can_be_removed_from_a_draft_and_replaced_on_a_published_news(): void
    {
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');

        $draft = $this->makeNews($editor);
        Livewire::test(EditNews::class, ['record' => $draft->getRouteKey()])
            ->fillForm(['featured_image' => null])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertNull($draft->fresh()?->featured_media_id);

        $published = $this->makeNews($editor, NewsStatus::Published);
        $other = $this->makeMedia($editor);
        Livewire::test(EditNews::class, ['record' => $published->getRouteKey()])
            ->set('data.featured_image', ['k' => $other->path])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($other->id, $published->fresh()?->featured_media_id);
    }

    public function test_model_refuses_to_lose_the_image_on_any_save_path(): void
    {
        $editor = $this->makePanelUser('editor');
        $published = $this->makeNews($editor, NewsStatus::Published);

        $published->featured_media_id = null;

        try {
            $published->save();
            $this->fail('حذف تصویر خبر منتشرشده باید رد شود');
        } catch (NewsWorkflowException $exception) {
            $this->assertStringContainsString('قابل حذف نیست', $exception->getMessage());
        }

        // خبر تازه هم با وضعیت زنده و بدون تصویر ساخته نمی‌شود
        $this->expectException(NewsWorkflowException::class);
        $this->makeNews($editor, NewsStatus::Published, withImage: false);
    }

    // ---- تاریخ زمان‌بندی ----

    public function test_scheduled_news_form_rejects_empty_or_past_date_and_accepts_future(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Scheduled);
        $this->actingAs($editor, 'admin');

        foreach ([null, now()->subHour()->toDateTimeString()] as $badDate) {
            Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
                ->fillForm(['published_at' => $badDate])
                ->call('save')
                ->assertHasErrors(['data.published_at']);
        }

        $future = now()->addDays(2)->startOfMinute();
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['published_at' => $future->toDateTimeString()])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertEquals($future->timestamp, $news->fresh()?->published_at?->timestamp);
    }

    public function test_schedule_requires_a_future_date_in_action_workflow_and_model(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Pending);
        $this->actingAs($editor, 'admin');

        Livewire::test(ListNews::class)
            ->callTableAction('schedule', $news, ['published_at' => now()->subMinute()->toDateTimeString()])
            ->assertHasTableActionErrors(['published_at']);
        $this->assertSame(NewsStatus::Pending, $news->fresh()?->status);

        try {
            app(NewsWorkflow::class)->schedule($news, $editor, now()->subMinute());
            $this->fail('زمان‌بندی در گذشته باید رد شود');
        } catch (NewsWorkflowException $exception) {
            $this->assertSame('زمان انتشار باید در آینده باشد.', $exception->getMessage());
        }

        // مسیرهای دیگر ذخیره (API آینده) هم از observer می‌گذرند
        $news->status = NewsStatus::Scheduled;
        $news->published_at = null;
        $this->expectException(NewsWorkflowException::class);
        $news->save();
    }

    // ---- مالکیت تصویر و alt ----

    public function test_reporter_can_only_pick_own_upload_or_the_current_image(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $stranger = $this->makePanelUser('reporter');
        $this->actingAs($reporter, 'admin');

        $foreign = $this->makeMedia($stranger);
        $own = $this->makeMedia($reporter);
        $news = $this->makeNews($reporter, overrides: ['featured_media_id' => $foreign->id]);
        $other = $this->makeNews($reporter, withImage: false);

        // دستکاری مسیر: تصویر دیگران برای خبر بدون تصویر
        Livewire::test(EditNews::class, ['record' => $other->getRouteKey()])
            ->fillForm(['featured_image' => ['k' => $foreign->path]])
            ->call('save')
            ->assertHasErrors(['data.featured_image']);
        $this->assertNull($other->fresh()?->featured_media_id);

        // تصویر خودش مجاز است
        Livewire::test(EditNews::class, ['record' => $other->getRouteKey()])
            ->fillForm(['featured_image' => ['k' => $own->path]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($own->id, $other->fresh()?->featured_media_id);

        // همان تصویر فعلی خبر (حتی متعلق به دیگری) مجاز می‌ماند
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame($foreign->id, $news->fresh()?->featured_media_id);
    }

    public function test_editor_may_pick_any_image(): void
    {
        $editor = $this->makePanelUser('editor');
        $foreign = $this->makeMedia($this->makePanelUser('reporter'));
        $news = $this->makeNews($editor, withImage: false);
        $this->actingAs($editor, 'admin');

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['featured_image' => ['k' => $foreign->path]])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame($foreign->id, $news->fresh()?->featured_media_id);
    }

    public function test_alt_is_editable_by_uploader_and_editor_but_ignored_for_other_reporters(): void
    {
        $uploader = $this->makePanelUser('reporter');
        $otherReporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $media = $this->makeMedia($uploader);
        $media->setTranslations('alt', ['fa' => 'اصلی']);
        $media->save();

        // خبرنگار دیگر خبر خودش را با همین تصویر دارد (تصویر فعلی)، ولی آپلودکننده نیست
        $news = $this->makeNews($otherReporter, overrides: ['featured_media_id' => $media->id]);
        $this->actingAs($otherReporter, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertFormFieldIsDisabled('featured_alt.fa')
            ->assertFormFieldIsDisabled('featured_alt.en');

        // درخواست دستکاری‌شده هم اثری ندارد (سمت سرور)
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->set('data.featured_alt.fa', 'هک')
            ->call('save');
        $this->assertSame('اصلی', $media->fresh()?->getTranslation('alt', 'fa'));

        $this->actingAs($uploader, 'admin');
        $mine = $this->makeNews($uploader, overrides: ['featured_media_id' => $media->id]);
        Livewire::test(EditNews::class, ['record' => $mine->getRouteKey()])
            ->assertFormFieldIsEnabled('featured_alt.fa')
            ->fillForm(['featured_alt' => ['fa' => 'آپلودکننده', 'en' => null]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('آپلودکننده', $media->fresh()?->getTranslation('alt', 'fa'));

        $this->actingAs($editor, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['featured_alt' => ['fa' => 'دبیر', 'en' => null]])
            ->call('save')
            ->assertHasNoFormErrors();
        $this->assertSame('دبیر', $media->fresh()?->getTranslation('alt', 'fa'));
    }

    public function test_news_edit_page_still_loads_author_even_though_it_is_hidden_in_json(): void
    {
        $editor = $this->makePanelUser('editor');
        $author = $this->makePanelUser('reporter');
        $news = $this->makeNews($author);
        $this->actingAs($editor, 'admin');

        $this->get(NewsResource::getUrl('edit', ['record' => $news]))->assertOk();
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertFormSet(['author_id' => $author->id])
            ->call('save')
            ->assertHasNoFormErrors();

        // ذخیره بدون تغییر نویسنده را عوض نمی‌کند
        $this->assertSame($author->id, $news->fresh()?->author_id);
    }

    public function test_media_uploaded_by_is_not_used_when_missing(): void
    {
        // تصویر بدون آپلودکننده (مثل تصویر خودکار) فقط توسط دبیر قابل تغییر alt است
        $reporter = $this->makePanelUser('reporter');
        Storage::disk('public')->put('media/x.webp', 'x');
        $orphan = Media::create(['path' => 'media/x.webp', 'disk' => 'public', 'mime' => 'image/webp', 'size' => 1, 'width' => 1, 'height' => 1]);
        $news = $this->makeNews($reporter, overrides: ['featured_media_id' => $orphan->id]);
        $this->actingAs($reporter, 'admin');

        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->assertFormFieldIsDisabled('featured_alt.fa');
    }
}
