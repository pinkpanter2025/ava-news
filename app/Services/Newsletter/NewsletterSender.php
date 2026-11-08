<?php

namespace App\Services\Newsletter;

use App\Mail\NewsletterMail;
use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use App\Support\EmailSwitch;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * ارسال خبرنامه به مشترکین فعال (تأییدشده و لغونکرده).
 *
 * چرا هر ایمیل جدا در صف: خطای یک گیرنده نباید بقیه را متوقف کند و لینک لغو برای هر مشترک یکتاست.
 * فقط وقتی EMAIL_ENABLED روشن است کار می‌کند؛ در غیر این صورت هیچ ایمیلی در صف نمی‌رود.
 */
class NewsletterSender
{
    /** سقف طول موضوع (نویسه) */
    public const MAX_SUBJECT_LENGTH = 150;

    /** سقف طول متن خبرنامه (نویسه) */
    public const MAX_BODY_LENGTH = 20000;

    /** هر چند مشترک یک‌بار از دیتابیس خوانده شود */
    private const CHUNK_SIZE = 500;

    public function __construct(private readonly ContentSanitizer $sanitizer) {}

    /**
     * صف‌کردن خبرنامه برای همه مشترکین فعال.
     *
     * @return int تعداد ایمیل‌های صف‌شده
     *
     * @throws AdminActionException
     */
    public function send(string $subject, string $body, User $actor): int
    {
        if (! EmailSwitch::enabled()) {
            throw new AdminActionException(EmailSwitch::DISABLED_MESSAGE.'؛ ارسال خبرنامه ممکن نیست.');
        }

        if (! Gate::forUser($actor)->allows('send', NewsletterSubscriber::class)) {
            throw new AdminActionException('شما اجازه ارسال خبرنامه را ندارید.');
        }

        $cleanSubject = mb_substr($this->sanitizer->singleLineText($subject), 0, self::MAX_SUBJECT_LENGTH);
        $cleanBody = $this->sanitizer->multilineText($body);

        if ($cleanSubject === '' || $cleanBody === '') {
            throw new AdminActionException('موضوع و متن خبرنامه نمی‌تواند خالی باشد.');
        }
        if (mb_strlen($cleanBody) > self::MAX_BODY_LENGTH) {
            throw new AdminActionException('متن خبرنامه حداکثر '.self::MAX_BODY_LENGTH.' نویسه می‌تواند باشد.');
        }

        $queued = $this->queueToActive($cleanSubject, $cleanBody);

        // فهرست ایمیل‌ها در لاگ نمی‌آید (داده شخصی)؛ فقط تعداد
        activity(NewsletterService::LOG_NAME)
            ->causedBy($actor)
            ->event('sent')
            ->withProperties(['recipients' => $queued])
            ->log('ارسال خبرنامه');

        return $queued;
    }

    /**
     * صف‌کردن یک خبرنامه‌ی از پیش پاک‌سازی‌شده برای همه‌ی مشترکین فعال (بدون کاربر و Gate).
     * فقط برای کار خودکار سیستم (خلاصه‌ی روزانه)؛ ارسال دستی مدیر همیشه از send با Gate می‌گذرد.
     * ایمیل خاموش باشد هیچ‌چیز صف نمی‌شود.
     */
    public function queueToActive(string $subject, string $body): int
    {
        if (! EmailSwitch::enabled()) {
            return 0;
        }

        $queued = 0;

        NewsletterSubscriber::query()->active()->orderBy('id')->chunkById(self::CHUNK_SIZE, function ($subscribers) use ($subject, $body, &$queued): void {
            foreach ($subscribers as $subscriber) {
                Mail::to($subscriber->email)->queue(new NewsletterMail($subject, $body, $this->unsubscribeUrl($subscriber)));
                $queued++;
            }
        });

        return $queued;
    }

    /** لینک امضاشده‌ی لغو عضویت؛ بدون انقضا چون ایمیل ممکن است ماه‌ها بعد باز شود */
    public function unsubscribeUrl(NewsletterSubscriber $subscriber): string
    {
        return URL::signedRoute('newsletter.unsubscribe', ['subscriber' => $subscriber->getKey()]);
    }
}
