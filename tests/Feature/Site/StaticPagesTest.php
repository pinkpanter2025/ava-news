<?php

namespace Tests\Feature\Site;

use App\Enums\NewsStatus;
use App\Mail\NewsletterConfirmMail;
use App\Models\ContactMessage;
use App\Models\Feature;
use App\Models\NewsletterSubscriber;
use App\Models\Page;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** چندرسانه‌ای، صفحه‌های ثابت، تماس با ما، عضویت خبرنامه و ۴۰۴ اختصاصی */
class StaticPagesTest extends TestCase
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
        RateLimiter::clear('contact');
    }

    private function toggleFeature(string $key, bool $enabled): void
    {
        $feature = Feature::query()->where('key', $key)->firstOrFail();
        $feature->is_enabled = $enabled;
        $feature->save();
        Cache::flush();
    }

    public function test_multimedia_filters_by_type_and_ignores_text_news(): void
    {
        $author = User::factory()->create();
        foreach (['video', 'podcast', 'text'] as $type) {
            $news = $this->makeNews($author, NewsStatus::Draft, ['type' => $type, 'published_at' => now()->subHour()]);
            $news->status = NewsStatus::Published;
            $news->save();
        }
        Cache::flush();

        $this->get('/multimedia')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('kind', 'multimedia')->has('items', 2)->has('filters', 4));
        $this->get('/multimedia?type=video')->assertInertia(fn (Assert $page) => $page
            ->has('items', 1)->where('items.0.type', 'video')->where('filters.1.active', true));
        // نوع نامعتبر یعنی همه
        $this->get('/multimedia?type=evil')->assertInertia(fn (Assert $page) => $page->has('items', 2));
    }

    public function test_static_page_shows_active_page_only(): void
    {
        $this->get('/page/'.rawurlencode('درباره-ما'))->assertOk()->assertInertia(fn (Assert $page) => $page
            ->component('site/page')->has('title')->has('body'));

        $page = Page::query()->where('slug_fa', 'درباره-ما')->firstOrFail();
        $page->is_active = false;
        $page->save();
        Cache::flush();

        $this->get('/page/'.rawurlencode('درباره-ما'))->assertNotFound();
        $this->get('/page/nope')->assertNotFound();
    }

    public function test_contact_message_is_saved_with_clean_text(): void
    {
        $this->post('/contact', ['name' => '<b>علی</b>', 'email' => 'ali@example.com', 'subject' => "موضوع\r\nBcc: x@y.z", 'body' => '<script>x</script>متن پیام تماس'])->assertRedirect()->assertSessionHasNoErrors();

        $message = ContactMessage::query()->firstOrFail();
        $this->assertSame('علی', $message->name);
        $this->assertStringNotContainsString("\n", $message->subject);
        $this->assertStringNotContainsString('<script>', $message->body);
        $this->assertFalse($message->is_read);
    }

    public function test_contact_validation_captcha_and_honeypot(): void
    {
        $valid = ['name' => 'علی', 'email' => 'ali@example.com', 'subject' => 'موضوع', 'body' => 'متن پیام کافی است'];
        // سقف ارسال جدا در تست بعدی سنجیده می‌شود؛ اینجا شمارنده‌ی آن قبل از هر تلاش پاک می‌شود
        $post = function (array $data) {
            Cache::flush();

            return $this->post('/contact', $data);
        };

        $post(['email' => 'bad'] + $valid)->assertSessionHasErrors('email');
        $post(['website' => 'spam'] + $valid)->assertSessionHasErrors('website');

        config(['captcha.enabled' => true]);
        $post($valid)->assertSessionHasErrors('captcha');
        $post(['captcha' => '00000'] + $valid)->assertSessionHasErrors('captcha');
        $this->assertSame(0, ContactMessage::query()->count());
    }

    public function test_contact_form_is_rate_limited_per_ip(): void
    {
        $valid = ['name' => 'علی', 'email' => 'ali@example.com', 'subject' => 'موضوع', 'body' => 'متن پیام کافی است'];

        // سه ارسال در ده دقیقه مجاز است و چهارمی ۴۲۹ می‌گیرد
        foreach (range(1, 3) as $i) {
            $this->post('/contact', $valid)->assertRedirect();
        }
        $this->post('/contact', $valid)->assertStatus(429);
    }

    public function test_newsletter_subscribe_with_email_enabled_needs_confirmation(): void
    {
        Mail::fake();

        $this->post('/newsletter/subscribe', ['email' => ' Reader@Example.COM '])->assertRedirect()->assertSessionHasNoErrors();

        $subscriber = NewsletterSubscriber::query()->firstOrFail();
        $this->assertSame('reader@example.com', $subscriber->email);
        $this->assertNull($subscriber->confirmed_at);
        Mail::assertQueued(NewsletterConfirmMail::class, 1);

        // لینک تأیید امضاشده؛ بدون امضا رد می‌شود
        $this->get('/newsletter/confirm/'.$subscriber->id)->assertForbidden();
        $signed = URL::temporarySignedRoute('newsletter.confirm', now()->addDay(), ['subscriber' => $subscriber->id]);
        $this->get($signed)->assertOk()->assertInertia(fn (Assert $page) => $page->component('site/message'));
        $this->assertNotNull($subscriber->fresh()?->confirmed_at);
    }

    public function test_newsletter_without_email_service_is_confirmed_directly_and_duplicates_are_silent(): void
    {
        Mail::fake();
        config(['mail.enabled' => false]);

        $this->post('/newsletter/subscribe', ['email' => 'a@example.com'])->assertRedirect();
        $this->post('/newsletter/subscribe', ['email' => 'A@example.com'])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, NewsletterSubscriber::query()->count());
        $this->assertNotNull(NewsletterSubscriber::query()->firstOrFail()->confirmed_at);
        Mail::assertNothingQueued();
    }

    public function test_newsletter_resubscribe_after_unsubscribe_and_validation(): void
    {
        Mail::fake();
        $subscriber = NewsletterSubscriber::create(['email' => 'gone@example.com', 'confirmed_at' => now()->subMonth(), 'unsubscribed_at' => now()->subDay()]);

        $this->post('/newsletter/subscribe', ['email' => 'gone@example.com'])->assertRedirect();
        $fresh = $subscriber->fresh();
        $this->assertNull($fresh?->unsubscribed_at);
        $this->assertNull($fresh?->confirmed_at, 'بعد از لغو باید دوباره تأیید کند');

        $this->post('/newsletter/subscribe', ['email' => 'not-an-email'])->assertSessionHasErrors('email');
        $this->post('/newsletter/subscribe', ['email' => 'b@example.com', 'website' => 'spam'])->assertSessionHasErrors('website');

        $this->toggleFeature('newsletter', false);
        $this->post('/newsletter/subscribe', ['email' => 'c@example.com'])->assertNotFound();
        $this->get('/newsletter')->assertNotFound();
    }

    public function test_newsletter_and_contact_pages_render(): void
    {
        $this->get('/newsletter')->assertOk()->assertInertia(fn (Assert $page) => $page->component('site/newsletter'));
        $this->get('/contact')->assertOk()->assertInertia(fn (Assert $page) => $page->component('site/contact')->where('captcha', false));
    }

    public function test_custom_404_page_for_public_html_requests_only(): void
    {
        $this->get('/no-such-page')->assertNotFound()->assertSee('site\/not-found', false);

        // JSON همان پاسخ پیش‌فرض را می‌گیرد
        $this->getJson('/no-such-page')->assertNotFound()->assertJsonMissingPath('component');
    }
}
