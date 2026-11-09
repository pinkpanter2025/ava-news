<?php

namespace Tests\Feature\Security;

use App\Enums\NewsStatus;
use App\Filament\Resources\News\Pages\EditNews;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Models\News;
use App\Models\Page;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** قفل همزمانی ویرایش: نفر دوم هشدار می‌گیرد، تغییراتش در فرم می‌ماند و فقط با تأیید جایگزین می‌شود */
class ConcurrentEditTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    public function test_second_editor_is_warned_and_keeps_their_changes_until_they_confirm(): void
    {
        $editorA = $this->makePanelUser('editor');
        $editorB = $this->makePanelUser('editor');
        $news = $this->makeNews($editorA, NewsStatus::Draft);

        // ویرایشگر الف فرم را باز می‌کند
        $this->actingAs($editorA, 'admin');
        $form = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);

        // در همین فاصله ویرایشگر ب ذخیره می‌کند
        $this->travel(5)->seconds();
        $this->actingAs($editorB, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])
            ->fillForm(['title' => ['fa' => 'تیتر ویرایشگر ب']])
            ->call('save')
            ->assertHasNoFormErrors();

        // ذخیره‌ی الف متوقف می‌شود: هشدار، متن ب سر جایش، فرم الف دست‌نخورده
        $this->actingAs($editorA, 'admin');
        $form->fillForm(['title' => ['fa' => 'تیتر ویرایشگر الف']])
            ->call('save')
            ->assertNotified('این مطلب در این فاصله تغییر کرده است')
            ->assertSchemaStateSet(['title.fa' => 'تیتر ویرایشگر الف']);
        $this->assertSame('تیتر ویرایشگر ب', $news->fresh()->getTranslation('title', 'fa'));

        // با تأیید آگاهانه («ذخیره و جایگزینی») تغییرات الف ذخیره می‌شود
        $form->dispatch('ava-overwrite-confirmed')->assertHasNoFormErrors();
        $this->assertSame('تیتر ویرایشگر الف', $news->fresh()->getTranslation('title', 'fa'));
    }

    public function test_publish_by_someone_else_also_triggers_the_warning(): void
    {
        $reporter = $this->makePanelUser('reporter');
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($reporter, NewsStatus::Draft);

        $this->actingAs($editor, 'admin');
        $form = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);

        $this->travel(5)->seconds();
        $other = News::query()->findOrFail($news->id);
        $other->status = NewsStatus::Published;
        $other->published_at = now();
        $other->save();

        $form->fillForm(['title' => ['fa' => 'تیتر تازه']])->call('save')->assertNotified('این مطلب در این فاصله تغییر کرده است');
        $this->assertNotSame('تیتر تازه', $news->fresh()->getTranslation('title', 'fa'));
    }

    public function test_own_consecutive_saves_never_warn(): void
    {
        $editor = $this->makePanelUser('editor');
        $news = $this->makeNews($editor, NewsStatus::Draft);
        $this->actingAs($editor, 'admin');

        $form = Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);
        $form->fillForm(['title' => ['fa' => 'یک']])->call('save')->assertHasNoFormErrors();
        $this->travel(5)->seconds();
        $form->fillForm(['title' => ['fa' => 'دو']])->call('save')->assertNotNotified('این مطلب در این فاصله تغییر کرده است');

        $this->assertSame('دو', $news->fresh()->getTranslation('title', 'fa'));
    }

    public function test_opening_a_record_someone_else_has_open_shows_a_presence_warning(): void
    {
        $editorA = $this->makePanelUser('editor');
        $editorB = $this->makePanelUser('editor');
        $news = $this->makeNews($editorA, NewsStatus::Draft);

        $this->actingAs($editorA, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()]);

        $this->actingAs($editorB, 'admin');
        Livewire::test(EditNews::class, ['record' => $news->getRouteKey()])->assertNotified('کس دیگری هم این مطلب را باز کرده است');
    }

    public function test_static_pages_are_guarded_too(): void
    {
        $this->seed(DatabaseSeeder::class);
        $editor = $this->makePanelUser('editor');
        $page = Page::query()->firstOrFail();

        $this->actingAs($editor, 'admin');
        $form = Livewire::test(EditPage::class, ['record' => $page->getRouteKey()]);

        $this->travel(5)->seconds();
        $other = Page::query()->findOrFail($page->id);
        $other->title = ['fa' => 'عنوان دیگر', 'en' => 'Other'];
        $other->save();

        $form->fillForm(['title' => ['fa' => 'عنوان من']])->call('save')->assertNotified('این مطلب در این فاصله تغییر کرده است');
        $this->assertSame('عنوان دیگر', $page->fresh()->getTranslation('title', 'fa'));
    }
}
