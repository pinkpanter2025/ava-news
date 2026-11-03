<?php

namespace Tests\Feature\Admin\Tools;

use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\NewsletterSubscribers\Pages\ListNewsletterSubscribers;
use App\Mail\ContactReplyMail;
use App\Mail\NewsletterMail;
use App\Models\ContactMessage;
use App\Models\NewsletterSubscriber;
use App\Services\AdminActionException;
use App\Services\Contact\ContactMessageService;
use App\Services\Newsletter\NewsletterSender;
use App\Support\EmailSwitch;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** کلید EMAIL_ENABLED: ارسال خبرنامه، پاسخ ایمیلی، لغو عضویت */
class EmailSwitchTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Mail::fake();
    }

    private function subscriber(string $email, bool $confirmed = true, bool $unsubscribed = false): NewsletterSubscriber
    {
        return NewsletterSubscriber::create([
            'email' => $email,
            'confirmed_at' => $confirmed ? now() : null,
            'unsubscribed_at' => $unsubscribed ? now() : null,
        ]);
    }

    private function message(): ContactMessage
    {
        return ContactMessage::create([
            'name' => 'علی',
            'email' => 'ali@example.com',
            'subject' => 'پیشنهاد',
            'body' => 'سلام، یک پیشنهاد دارم.',
        ]);
    }

    // ---- ارسال خبرنامه ----

    public function test_newsletter_is_queued_per_active_subscriber_only_when_email_is_enabled(): void
    {
        config(['mail.enabled' => true]);
        $this->subscriber('a@example.com');
        $this->subscriber('b@example.com');
        $this->subscriber('pending@example.com', confirmed: false);
        $this->subscriber('gone@example.com', unsubscribed: true);

        $count = app(NewsletterSender::class)->send('خبرنامه هفته', "متن اول\nمتن دوم", $this->makePanelUser('editor'));

        $this->assertSame(2, $count);
        Mail::assertQueued(NewsletterMail::class, 2);
        Mail::assertQueued(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('a@example.com') && $mail->mailSubject === 'خبرنامه هفته');
        Mail::assertNotQueued(NewsletterMail::class, fn (NewsletterMail $mail): bool => $mail->hasTo('gone@example.com') || $mail->hasTo('pending@example.com'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'newsletter', 'event' => 'sent']);
    }

    public function test_newsletter_is_refused_when_email_is_disabled(): void
    {
        config(['mail.enabled' => false]);
        $this->subscriber('a@example.com');

        try {
            app(NewsletterSender::class)->send('موضوع', 'متن', $this->makePanelUser('editor'));
            $this->fail('ارسال با سرویس ایمیل خاموش باید رد شود.');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString(EmailSwitch::DISABLED_MESSAGE, $exception->getMessage());
        }

        Mail::assertNothingQueued();
    }

    public function test_send_button_is_disabled_with_a_reason_when_email_is_off_and_works_when_on(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $this->subscriber('a@example.com');

        config(['mail.enabled' => false]);
        Livewire::test(ListNewsletterSubscribers::class)
            ->assertActionVisible(TestAction::make('sendNewsletter')->table())
            ->assertActionDisabled(TestAction::make('sendNewsletter')->table());

        config(['mail.enabled' => true]);
        Livewire::test(ListNewsletterSubscribers::class)
            ->assertActionEnabled(TestAction::make('sendNewsletter')->table())
            ->callAction(TestAction::make('sendNewsletter')->table(), ['subject' => 'سلام', 'body' => 'متن خبرنامه'])
            ->assertNotified('خبرنامه در صف ارسال قرار گرفت');

        Mail::assertQueued(NewsletterMail::class, 1);
    }

    public function test_reporter_cannot_send_a_newsletter(): void
    {
        config(['mail.enabled' => true]);
        $this->subscriber('a@example.com');

        $this->expectException(AdminActionException::class);

        app(NewsletterSender::class)->send('موضوع', 'متن', $this->makePanelUser('reporter'));
    }

    public function test_newsletter_subject_and_body_are_plain_text_and_validated(): void
    {
        config(['mail.enabled' => true]);
        $this->subscriber('a@example.com');
        $editor = $this->makePanelUser('editor');

        app(NewsletterSender::class)->send("موضوع\r\nBcc: evil@example.com", '<script>alert(1)</script>متن', $editor);

        Mail::assertQueued(NewsletterMail::class, function (NewsletterMail $mail): bool {
            return ! str_contains($mail->mailSubject, "\n") && ! str_contains($mail->mailSubject, "\r")
                && ! str_contains($mail->messageBody, '<script>');
        });

        $this->expectException(AdminActionException::class);
        app(NewsletterSender::class)->send('   ', '   ', $editor);
    }

    // ---- لغو عضویت ----

    public function test_unsubscribe_link_is_signed_and_marks_the_subscriber(): void
    {
        $subscriber = $this->subscriber('a@example.com');
        $url = app(NewsletterSender::class)->unsubscribeUrl($subscriber);

        $this->get($url)->assertOk()->assertSee('لغو شد');

        $this->assertNotNull($subscriber->fresh()?->unsubscribed_at);
        $this->assertNull(NewsletterSubscriber::query()->active()->where('email', 'a@example.com')->first());

        // لینک بدون امضا یا دست‌کاری‌شده رد می‌شود
        $other = $this->subscriber('b@example.com');
        $this->get(URL::route('newsletter.unsubscribe', ['subscriber' => $other->id]))->assertForbidden();
        $this->get($url.'x')->assertForbidden();
        $this->assertNull($other->fresh()?->unsubscribed_at);
    }

    public function test_unsubscribe_twice_keeps_the_first_date(): void
    {
        $subscriber = $this->subscriber('a@example.com');
        $url = app(NewsletterSender::class)->unsubscribeUrl($subscriber);

        $this->get($url);
        $first = $subscriber->fresh()?->unsubscribed_at;
        $this->travel(2)->hours();
        $this->get($url)->assertOk();

        $this->assertTrue($subscriber->fresh()?->unsubscribed_at?->equalTo($first));
    }

    public function test_newsletter_mail_has_unsubscribe_link_and_header(): void
    {
        $mail = new NewsletterMail('موضوع', 'متن', 'https://example.test/unsub');

        $this->assertStringContainsString('https://example.test/unsub', $mail->render());
        $this->assertSame('<https://example.test/unsub>', $mail->headers()->text['List-Unsubscribe']);
    }

    // ---- پاسخ به پیام تماس ----

    public function test_email_reply_is_refused_when_email_is_disabled_but_text_reply_is_recorded(): void
    {
        config(['mail.enabled' => false]);
        $editor = $this->makePanelUser('editor');
        $message = $this->message();

        try {
            app(ContactMessageService::class)->reply($message, 'پاسخ', $editor);
            $this->fail('پاسخ ایمیلی باید رد شود.');
        } catch (AdminActionException $exception) {
            $this->assertStringContainsString(EmailSwitch::DISABLED_MESSAGE, $exception->getMessage());
        }
        $this->assertNull($message->fresh()?->replied_at);

        app(ContactMessageService::class)->recordReply($message, "پاسخ تلفنی\nانجام شد", $editor);

        $fresh = $message->fresh();
        $this->assertNotNull($fresh?->replied_at);
        $this->assertSame($editor->id, $fresh?->replied_by);
        $this->assertSame("پاسخ تلفنی\nانجام شد", $fresh?->reply_body);
        Mail::assertNothingQueued();
        $this->assertDatabaseHas('activity_log', ['log_name' => 'contact', 'event' => 'reply_recorded']);
    }

    public function test_reply_button_is_disabled_when_email_is_off_and_record_button_works(): void
    {
        config(['mail.enabled' => false]);
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $message = $this->message();

        Livewire::test(ListContactMessages::class)
            ->assertActionDisabled(TestAction::make('reply')->table($message))
            ->callAction(TestAction::make('recordReply')->table($message), ['body' => 'ثبت شد'])
            ->assertNotified('پاسخ ثبت شد');

        $this->assertNotNull($message->fresh()?->replied_at);
        Mail::assertNothingQueued();
    }

    public function test_email_reply_still_queues_when_email_is_enabled(): void
    {
        config(['mail.enabled' => true]);
        $message = $this->message();

        app(ContactMessageService::class)->reply($message, 'ممنون', $this->makePanelUser('editor'));

        Mail::assertQueued(ContactReplyMail::class, 1);
    }

    public function test_record_reply_needs_permission_and_text_and_only_once(): void
    {
        $message = $this->message();

        try {
            app(ContactMessageService::class)->recordReply($message, 'متن', $this->makePanelUser('reporter'));
            $this->fail('خبرنگار اجازه ثبت پاسخ ندارد.');
        } catch (AdminActionException) {
            $this->assertNull($message->fresh()?->replied_at);
        }

        $editor = $this->makePanelUser('editor');
        try {
            app(ContactMessageService::class)->recordReply($message, '  ', $editor);
            $this->fail('متن خالی باید رد شود.');
        } catch (AdminActionException) {
            $this->assertNull($message->fresh()?->replied_at);
        }

        app(ContactMessageService::class)->recordReply($message, 'یک بار', $editor);
        $this->expectException(AdminActionException::class);
        app(ContactMessageService::class)->recordReply($message->fresh(), 'بار دوم', $editor);
    }

    public function test_switch_reads_the_config_value(): void
    {
        config(['mail.enabled' => false]);
        $this->assertFalse(EmailSwitch::enabled());

        config(['mail.enabled' => true]);
        $this->assertTrue(EmailSwitch::enabled());
    }
}
