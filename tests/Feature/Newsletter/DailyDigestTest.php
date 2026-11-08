<?php

namespace Tests\Feature\Newsletter;

use App\Enums\NewsStatus;
use App\Filament\Pages\SiteSettings;
use App\Filament\Resources\NewsletterSubscribers\Pages\ListNewsletterSubscribers;
use App\Mail\NewsletterMail;
use App\Models\Feature;
use App\Models\News;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\Newsletter\DailyDigest;
use App\Services\SettingService;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** خلاصه‌ی روزانه‌ی خبرنامه: محتوا، ساعت قابل تنظیم، یک‌بار در روز، ایمیل خاموش، پیش‌نمایش پنل */
class DailyDigestTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private User $author;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        $this->setUpNews();
        $this->seed(DatabaseSeeder::class);
        $this->author = User::factory()->create();
        Mail::fake();
        // ساعت ثابت: ۱۲ ظهر تا «امروز» و «دیروز» با اختلاف ساعت خراب نشوند
        $this->travelTo(now()->setTime(12, 0));
    }

    private function published(string $title, \DateTimeInterface $at): News
    {
        $news = $this->makeNews($this->author, NewsStatus::Draft, ['title' => ['fa' => $title, 'en' => null], 'published_at' => $at]);
        $news->status = NewsStatus::Published;
        $news->save();

        return $news;
    }

    private function subscriber(string $email, bool $active = true): NewsletterSubscriber
    {
        return NewsletterSubscriber::create(['email' => $email, 'confirmed_at' => $active ? now() : null]);
    }

    public function test_digest_lists_only_todays_published_news_up_to_ten_with_links(): void
    {
        $today = $this->published('خبر امروز اول', now()->subHour());
        $this->published('خبر دیروز', now()->subDay());
        $this->makeNews($this->author, NewsStatus::Draft, ['title' => ['fa' => 'پیش‌نویس امروز', 'en' => null]]);
        foreach (range(1, 12) as $i) {
            $this->published('خبر شماره '.$i, now()->subHours(2)->subMinutes($i));
        }

        $digest = app(DailyDigest::class)->build(now());

        $this->assertNotNull($digest);
        $this->assertSame(10, $digest['count']);
        $this->assertStringContainsString('خبر امروز اول', $digest['body']);
        $this->assertStringContainsString(url($today->publicPath('fa')), $digest['body']);
        $this->assertStringNotContainsString('خبر دیروز', $digest['body']);
        $this->assertStringNotContainsString('پیش‌نویس امروز', $digest['body']);
        $this->assertStringContainsString('خلاصه‌ی اخبار', $digest['subject']);

        $this->assertNull(app(DailyDigest::class)->build(now()->subDays(5)));
    }

    public function test_it_sends_once_a_day_at_the_configured_hour_with_unsubscribe_links(): void
    {
        config(['mail.enabled' => true]);
        $this->published('خبر امروز', now()->subHour());
        $this->subscriber('a@example.com');
        $this->subscriber('b@example.com');
        $this->subscriber('pending@example.com', active: false);
        app(SettingService::class)->set(DailyDigest::HOUR_KEY, 14);

        // ساعت دیگر: هیچ ارسالی
        $this->artisan('ava:send-daily-digest')->assertSuccessful();
        Mail::assertNothingQueued();

        $this->travelTo(now()->setTime(14, 5));
        $this->artisan('ava:send-daily-digest')->assertSuccessful();
        Mail::assertQueued(NewsletterMail::class, 2);
        Mail::assertQueued(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('a@example.com') && str_contains($mail->unsubscribeUrl, 'newsletter/unsubscribe'));
        Mail::assertNotQueued(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('pending@example.com'));

        // همان روز و همان ساعت دوباره: ارسال تکراری نیست
        $this->artisan('ava:send-daily-digest')->assertSuccessful();
        Mail::assertQueued(NewsletterMail::class, 2);

        // روز بعد (با خبر تازه) دوباره می‌فرستد
        $this->travelTo(now()->addDay()->setTime(14, 5));
        $this->published('خبر روز بعد', now()->subHour());
        $this->artisan('ava:send-daily-digest')->assertSuccessful();
        Mail::assertQueued(NewsletterMail::class, 4);
    }

    public function test_with_email_disabled_nothing_is_sent_and_only_the_log_records_it(): void
    {
        config(['mail.enabled' => false]);
        $this->published('خبر امروز', now()->subHour());
        $this->subscriber('a@example.com');
        Log::spy();

        $this->artisan('ava:send-daily-digest', ['--force' => true])->assertSuccessful();

        Mail::assertNothingQueued();
        Log::shouldHaveReceived('info')->withArgs(fn (string $message): bool => str_contains($message, 'email service is disabled'))->once();
        // ارسال‌شده ثبت نشد تا با روشن شدن ایمیل همان روز بتوان فرستاد
        $this->assertNull(app(SettingService::class)->get(DailyDigest::LAST_SENT_KEY));
    }

    public function test_feature_flag_and_empty_days_stop_the_digest(): void
    {
        config(['mail.enabled' => true]);
        $this->subscriber('a@example.com');

        // امروز خبری نیست
        $this->artisan('ava:send-daily-digest', ['--force' => true])->assertSuccessful();
        Mail::assertNothingQueued();

        $this->published('خبر امروز', now()->subHour());
        $feature = Feature::query()->where('key', 'daily_digest')->firstOrFail();
        $feature->is_enabled = false;
        $feature->save();
        $this->artisan('ava:send-daily-digest', ['--force' => true])->assertSuccessful();
        Mail::assertNothingQueued();
    }

    public function test_invalid_hour_falls_back_to_the_default_and_settings_page_validates_the_hour(): void
    {
        $settings = app(SettingService::class);
        $settings->set(DailyDigest::HOUR_KEY, 99);
        $this->assertSame(20, app(DailyDigest::class)->hour());
        $settings->set(DailyDigest::HOUR_KEY, 7);
        $this->assertSame(7, app(DailyDigest::class)->hour());

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(SiteSettings::class)->assertSet('data.newsletter_digest_hour', 7)
            ->fillForm(['newsletter_digest_hour' => 21, 'social_links' => []])->call('save')->assertHasNoFormErrors();
        $this->assertSame(21, app(DailyDigest::class)->hour());

        foreach ([-1, 24, 'abc'] as $invalid) {
            Livewire::test(SiteSettings::class)->fillForm(['newsletter_digest_hour' => $invalid])->call('save')->assertHasFormErrors(['newsletter_digest_hour']);
        }
    }

    public function test_panel_preview_is_a_sandboxed_frame_with_escaped_content_and_sends_nothing(): void
    {
        config(['mail.enabled' => false]);
        $this->published('خبر <b>پیش‌نمایش</b>', now()->subHour());
        $this->actingAs($this->makePanelUser('editor'), 'admin');

        $html = app(DailyDigest::class)->previewHtml(now());

        $this->assertStringContainsString('<iframe sandbox=""', $html);
        $this->assertStringContainsString('srcdoc="', $html);
        $this->assertStringNotContainsString('<b>پیش‌نمایش</b>', $html);
        $this->assertStringContainsString('سرویس ایمیل خاموش است', $html);
        $this->assertStringContainsString('خلاصه‌ی اخبار', html_entity_decode($html));

        // دکمه‌ی پیش‌نمایش در فهرست مشترکین هست و مودال را باز می‌کند
        Livewire::test(ListNewsletterSubscribers::class)
            ->mountAction(TestAction::make('digestPreview')->table())
            ->assertActionMounted(TestAction::make('digestPreview')->table());

        Mail::assertNothingQueued();
        $this->assertSame('<p>امروز هنوز خبری منتشر نشده و خلاصه‌ای ارسال نمی‌شود.</p>', app(DailyDigest::class)->previewHtml(now()->subDays(9)));
    }
}
