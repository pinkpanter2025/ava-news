<?php

namespace App\Services\Newsletter;

use App\Mail\NewsletterConfirmMail;
use App\Models\NewsletterSubscriber;
use App\Support\EmailSwitch;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * عضویت خبرنامه از سایت عمومی (خود بازدیدکننده، نه مدیر).
 *
 * چرا خروجی یکسان: نتیجه (تازه، تکراری، لغوشده) به بیرون لو نمی‌رود تا کسی نتواند فهرست مشترک‌ها را حدس بزند.
 * با ایمیل روشن، عضویت تا زدن لینک تأیید (امضاشده، ۳ روزه) فعال نمی‌شود؛ با ایمیل خاموش (EMAIL_ENABLED)
 * مستقیم تأییدشده ثبت می‌شود، چون راهی برای فرستادن لینک نیست.
 */
class PublicSubscription
{
    public const CONFIRM_DAYS = 3;

    public function subscribe(string $rawEmail): void
    {
        $email = NewsletterService::normalizeEmail($rawEmail);
        $needsConfirmation = EmailSwitch::enabled();

        $subscriber = NewsletterSubscriber::query()->where('email', $email)->first();

        if ($subscriber !== null && $subscriber->confirmed_at !== null && $subscriber->unsubscribed_at === null) {
            return; // قبلاً فعال است؛ بدون هیچ تغییر و بدون ایمیل اضافه
        }

        $subscriber ??= new NewsletterSubscriber;
        $subscriber->email = $email;
        $subscriber->unsubscribed_at = null;
        // عضو لغوشده‌ی قبلی هم دوباره باید تأیید کند (با ایمیل روشن)
        $subscriber->confirmed_at = $needsConfirmation ? null : now();
        $subscriber->save();

        if ($needsConfirmation) {
            Mail::to($email)->queue(new NewsletterConfirmMail(URL::temporarySignedRoute(
                'newsletter.confirm',
                now()->addDays(self::CONFIRM_DAYS),
                ['subscriber' => $subscriber->id],
            )));
        }
    }

    /** تأیید ایمیل با لینک امضاشده؛ اجرای دوباره‌ی لینک بی‌اثر است */
    public function confirm(NewsletterSubscriber $subscriber): void
    {
        if ($subscriber->confirmed_at === null) {
            $subscriber->confirmed_at = now();
            $subscriber->unsubscribed_at = null;
            $subscriber->save();
        }
    }
}
