<?php

namespace Tests\Feature\Site;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Models\ContactMessage;
use App\Models\Page;
use App\Services\SettingService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** فرم تماس زیر صفحه‌ی ثابت «تماس با ما» (فارسی و انگلیسی)، ثبت پیام و دیده شدن در پنل */
class ContactPageFormTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->seed(DatabaseSeeder::class);
        Cache::flush();
    }

    /** صفحه‌ی «تماس با ما» همان صفحه‌ی ساخته‌شده توسط seeder است (فارسی tamas-ba-ma و انگلیسی contact-us) */
    private function contactPage(bool $withForm = true): Page
    {
        $page = Page::query()->where('slug_en', 'contact-us')->firstOrFail();
        $page->show_contact_form = $withForm;
        $page->save();

        return $page;
    }

    public function test_static_contact_page_gets_the_form_flag_and_live_captcha_state_in_both_languages(): void
    {
        $this->contactPage();

        $this->get('/page/'.rawurlencode('تماس-با-ما'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/page')
            ->where('show_contact_form', true)
            ->has('captcha'));
        $this->get('/en/page/contact-us')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('show_contact_form', true)
            ->where('title', 'Contact Us'));
    }

    public function test_ordinary_pages_do_not_get_the_form(): void
    {
        $this->contactPage(withForm: false);

        $this->get('/page/'.rawurlencode('تماس-با-ما'))->assertInertia(fn (Assert $page) => $page->where('show_contact_form', false));
    }

    public function test_contact_details_come_from_site_settings_on_every_page(): void
    {
        $settings = app(SettingService::class);
        $settings->set('contact_email', 'desk@example.org');
        $settings->set('contact_phone', '021-12345678');
        $settings->set('contact_address', ['fa' => 'تهران', 'en' => 'Tehran']);
        $this->contactPage();

        $this->get('/page/'.rawurlencode('تماس-با-ما'))->assertInertia(fn (Assert $page) => $page
            ->where('settings.contact_email', 'desk@example.org')
            ->where('settings.contact_phone', '021-12345678')
            ->where('settings.contact_address.fa', 'تهران'));
    }

    public function test_message_sent_from_the_page_is_saved_and_listed_in_the_panel(): void
    {
        $this->contactPage();
        $this->get('/page/'.rawurlencode('تماس-با-ما'));

        $this->from('/page/'.rawurlencode('تماس-با-ما'))
            ->post('/contact', ['name' => 'علی', 'email' => 'ali@example.com', 'subject' => 'پیشنهاد', 'body' => 'متن پیام آزمایشی برای تماس'])
            ->assertRedirect('/page/'.rawurlencode('تماس-با-ما'))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, ContactMessage::query()->count());
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        Livewire::test(ListContactMessages::class)->assertSee('پیشنهاد');
    }

    public function test_english_page_posts_to_the_english_route_and_the_form_texts_exist_in_persian(): void
    {
        $this->contactPage();

        $this->from('/en/page/contact-us')
            ->post('/en/contact', ['name' => 'Sam', 'email' => 'sam@example.com', 'subject' => 'Hello there', 'body' => 'A message from the English page'])
            ->assertRedirect('/en/page/contact-us')
            ->assertSessionHasNoErrors();

        $this->assertSame('Hello there', ContactMessage::query()->value('subject'));
        // پیام موفقیت فارسی در فایل ترجمه‌ی سایت هست
        $this->assertStringContainsString('پیام شما ثبت شد', (string) file_get_contents(resource_path('js/lang/fa.ts')));
    }

    public function test_admin_can_switch_the_form_on_from_the_page_form(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        Livewire::test(CreatePage::class)
            ->fillForm([
                'title' => ['fa' => 'تماس ما', 'en' => 'Reach us'],
                'body' => ['fa' => '<p>متن</p>', 'en' => '<p>text</p>'],
                'is_active' => true,
                'show_contact_form' => true,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $this->assertTrue(Page::query()->orderByDesc('id')->firstOrFail()->show_contact_form);
        $this->assertSame('تماس ما', Page::query()->orderByDesc('id')->firstOrFail()->getTranslation('title', 'fa'));
    }
}
