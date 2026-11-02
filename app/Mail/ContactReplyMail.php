<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * ایمیل پاسخ به پیام فرم تماس؛ در صف ارسال می‌شود تا پنل منتظر سرور ایمیل نماند.
 * فقط مقدارهای ساده نگه داشته می‌شود (نه مدل)، پس اگر پیام بعداً تغییر کند یا حذف شود ایمیل همان است که تأیید شده بود.
 */
class ContactReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /**
     * @param  string  $mailSubject  موضوع پاک‌سازی‌شده (بدون CR/LF)
     * @param  string  $recipientName  نام فرستنده‌ی پیام اصلی
     * @param  string  $replyBody  متن پاسخ (متن ساده)
     * @param  string  $originalBody  متن پیام اصلی برای نقل‌قول
     */
    public function __construct(
        public readonly string $mailSubject,
        public readonly string $recipientName,
        public readonly string $replyBody,
        public readonly string $originalBody,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->mailSubject);
    }

    public function content(): Content
    {
        return new Content(view: 'mail.contact-reply');
    }
}
