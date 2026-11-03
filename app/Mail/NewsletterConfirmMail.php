<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** ایمیل تأیید عضویت خبرنامه (لینک امضاشده)؛ در صف ارسال می‌شود */
class NewsletterConfirmMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    public function __construct(public readonly string $confirmUrl) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'تأیید عضویت در خبرنامه');
    }

    public function content(): Content
    {
        return new Content(view: 'mail.newsletter-confirm');
    }
}
