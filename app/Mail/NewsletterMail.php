<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Mail\Mailables\Headers;
use Illuminate\Queue\SerializesModels;

/**
 * ایمیل خبرنامه؛ برای هر مشترک جدا در صف می‌رود تا خطای یک گیرنده بقیه را متوقف نکند.
 * فقط مقدارهای ساده نگه داشته می‌شود (نه مدل)، پس تغییر یا حذف بعدی مشترک روی ایمیل صف‌شده اثری ندارد.
 */
class NewsletterMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  string  $mailSubject  موضوع پاک‌سازی‌شده (بدون CR/LF)
     * @param  string  $messageBody  متن ساده خبرنامه
     * @param  string  $unsubscribeUrl  لینک امضاشده‌ی لغو عضویت همین مشترک
     */
    public function __construct(
        public readonly string $mailSubject,
        public readonly string $messageBody,
        public readonly string $unsubscribeUrl,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.newsletter');
    }

    /** هدر استاندارد لغو عضویت؛ Gmail و دیگران دکمه «لغو اشتراک» خودشان را نشان می‌دهند */
    public function headers(): Headers
    {
        return new Headers(text: ['List-Unsubscribe' => '<'.$this->unsubscribeUrl.'>']);
    }
}
