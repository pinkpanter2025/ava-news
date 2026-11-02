<?php

namespace Tests\Feature\Admin\Tools;

use App\Filament\Resources\ContactMessages\ContactMessageResource;
use App\Filament\Resources\ContactMessages\Pages\ListContactMessages;
use App\Filament\Resources\ContactMessages\Pages\ViewContactMessage;
use App\Mail\ContactReplyMail;
use App\Models\ContactMessage;
use App\Services\AdminActionException;
use App\Services\Contact\ContactMessageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\TestCase;

/** پیام‌های تماس: خوانده/نخوانده، badge، پاسخ ایمیلی در صف، جلوگیری از header injection و دسترسی‌ها */
class ContactMessageTest extends TestCase
{
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpAdminPanel();
        Cache::flush();
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function makeMessage(array $overrides = []): ContactMessage
    {
        return ContactMessage::create($overrides + [
            'name' => 'علی رضایی',
            'email' => 'ali@example.com',
            'subject' => 'پیشنهاد',
            'body' => 'سلام، یک پیشنهاد دارم.',
        ]);
    }

    public function test_access_by_role(): void
    {
        $this->actingAs($this->makePanelUser('reporter'), 'admin');
        $this->assertFalse(ContactMessageResource::canAccess());
        $this->get(ContactMessageResource::getUrl())->assertForbidden();

        foreach (['editor', 'chief_editor', 'super_admin'] as $role) {
            $this->actingAs($this->makePanelUser($role), 'admin');
            $this->assertTrue(ContactMessageResource::canAccess(), $role);
            $this->get(ContactMessageResource::getUrl())->assertOk();
        }
    }

    public function test_email_is_hidden_from_json(): void
    {
        $this->assertArrayNotHasKey('email', $this->makeMessage()->toArray());
    }

    public function test_opening_a_message_marks_it_read_and_updates_the_badge(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $message = $this->makeMessage();
        $this->makeMessage();
        $this->assertSame('۲', ContactMessageResource::getNavigationBadge());

        Livewire::test(ViewContactMessage::class, ['record' => $message->getKey()])->assertOk();

        $this->assertTrue($message->fresh()?->is_read);
        $this->assertSame('۱', ContactMessageResource::getNavigationBadge());
    }

    public function test_toggle_read_and_unread(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $message = $this->makeMessage();

        Livewire::test(ListContactMessages::class)->callTableAction('toggleRead', $message);
        $this->assertTrue($message->fresh()?->is_read);

        Livewire::test(ListContactMessages::class)->callTableAction('toggleRead', $message);
        $this->assertFalse($message->fresh()?->is_read);
    }

    public function test_filters_read_unread_and_replied(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $unread = $this->makeMessage();
        $read = $this->makeMessage(['is_read' => true]);
        $replied = $this->makeMessage(['is_read' => true, 'replied_at' => now()]);

        Livewire::test(ListContactMessages::class)
            ->assertCanSeeTableRecords([$unread, $read, $replied])
            ->filterTable('is_read', false)
            ->assertCanSeeTableRecords([$unread])
            ->assertCanNotSeeTableRecords([$read, $replied]);

        Livewire::test(ListContactMessages::class)
            ->filterTable('replied', true)
            ->assertCanSeeTableRecords([$replied])
            ->assertCanNotSeeTableRecords([$unread, $read]);

        Livewire::test(ListContactMessages::class)
            ->filterTable('replied', false)
            ->assertCanSeeTableRecords([$unread, $read])
            ->assertCanNotSeeTableRecords([$replied]);
    }

    public function test_reply_is_queued_and_recorded(): void
    {
        Mail::fake();
        $editor = $this->makePanelUser('editor');
        $this->actingAs($editor, 'admin');
        $message = $this->makeMessage();

        Livewire::test(ListContactMessages::class)
            ->callTableAction('reply', $message, ['body' => "ممنون از پیشنهاد شما.\nبررسی می‌کنیم."])
            ->assertNotified();

        Mail::assertQueued(ContactReplyMail::class, fn (ContactReplyMail $mail): bool => $mail->hasTo('ali@example.com')
            && $mail->mailSubject === 'Re: پیشنهاد'
            && ! $mail->hasReplyTo('ali@example.com'));

        $message->refresh();
        $this->assertNotNull($message->replied_at);
        $this->assertSame($editor->id, $message->replied_by);
        $this->assertSame("ممنون از پیشنهاد شما.\nبررسی می‌کنیم.", $message->reply_body);
        $this->assertTrue($message->is_read);

        // به همان پیام دوباره پاسخ داده نمی‌شود
        Livewire::test(ListContactMessages::class)->assertTableActionHidden('reply', $message);
        $this->expectException(AdminActionException::class);
        app(ContactMessageService::class)->reply($message, 'دوباره', $editor);
    }

    public function test_reply_subject_cannot_inject_headers(): void
    {
        Mail::fake();
        $editor = $this->makePanelUser('editor');
        $message = $this->makeMessage(['subject' => "Hello\r\nBcc: evil@example.com\nX-Test: 1"]);

        app(ContactMessageService::class)->reply($message, 'پاسخ', $editor);

        Mail::assertQueued(ContactReplyMail::class, function (ContactReplyMail $mail): bool {
            $this->assertStringNotContainsString("\r", $mail->mailSubject);
            $this->assertStringNotContainsString("\n", $mail->mailSubject);
            $this->assertSame('Re: Hello Bcc: evil@example.com X-Test: 1', $mail->mailSubject);

            return true;
        });
    }

    public function test_invalid_or_injected_recipient_email_is_rejected(): void
    {
        Mail::fake();
        $editor = $this->makePanelUser('editor');

        foreach (["ali@example.com\r\nBcc: evil@example.com", 'not-an-email', ''] as $email) {
            $message = $this->makeMessage(['email' => $email]);

            try {
                app(ContactMessageService::class)->reply($message, 'پاسخ', $editor);
                $this->fail('ایمیل نامعتبر باید رد شود');
            } catch (AdminActionException) {
                $this->assertNull($message->fresh()?->replied_at);
            }
        }

        Mail::assertNothingQueued();
    }

    public function test_reply_requires_text_and_permission(): void
    {
        Mail::fake();
        $editor = $this->makePanelUser('editor');
        $message = $this->makeMessage();

        try {
            app(ContactMessageService::class)->reply($message, "  <b></b> \n ", $editor);
            $this->fail('متن خالی باید رد شود');
        } catch (AdminActionException) {
            $this->assertNull($message->fresh()?->replied_at);
        }

        $this->expectException(AdminActionException::class);
        app(ContactMessageService::class)->reply($message, 'پاسخ', $this->makePanelUser('reporter'));
    }

    public function test_only_super_admin_can_delete_messages(): void
    {
        $message = $this->makeMessage();

        $this->actingAs($this->makePanelUser('chief_editor'), 'admin');
        Livewire::test(ListContactMessages::class)->assertTableActionHidden('delete', $message);
        $this->assertNotNull(ContactMessage::query()->find($message->id));

        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        Livewire::test(ListContactMessages::class)->callTableAction('delete', $message);
        $this->assertNull(ContactMessage::query()->find($message->id));
    }

    public function test_message_text_is_escaped_when_displayed(): void
    {
        $this->actingAs($this->makePanelUser('editor'), 'admin');
        $message = $this->makeMessage(['body' => '<script>alert("x")</script><img src=x onerror=alert(1)>', 'subject' => '<b>موضوع</b>']);

        Livewire::test(ViewContactMessage::class, ['record' => $message->getKey()])
            ->assertDontSeeHtml('<script>alert("x")</script>')
            ->assertDontSeeHtml('<img src=x onerror=alert(1)>')
            ->assertSee('alert(', false);
    }

    public function test_reply_email_is_rtl_persian_and_escapes_content(): void
    {
        $html = (new ContactReplyMail('Re: موضوع', 'علی', 'متن <b>پاسخ</b>', 'پیام <i>اصلی</i>'))->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('علی عزیز، سلام', $html);
        $this->assertStringContainsString('&lt;b&gt;پاسخ&lt;/b&gt;', $html);
        $this->assertStringNotContainsString('<b>پاسخ</b>', $html);
    }
}
