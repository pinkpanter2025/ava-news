<?php

namespace App\Support;

/**
 * کلید سراسری سرویس ایمیل (EMAIL_ENABLED در .env).
 *
 * چرا کلید جدا از MAIL_MAILER: در توسعه mailer روی log است و «ارسال» موفق به نظر می‌رسد ولی به کسی نمی‌رسد؛
 * تا سرویس ایمیل واقعی راه نیفتاده، قابلیت‌هایی که به ایمیل واقعی نیاز دارند (فراموشی رمز، تأیید ایمیل،
 * ارسال خبرنامه، پاسخ ایمیلی) باید صریحاً خاموش باشند، نه بی‌صدا شکست بخورند.
 */
final class EmailSwitch
{
    public const DISABLED_MESSAGE = 'سرویس ایمیل فعال نیست';

    public static function enabled(): bool
    {
        return (bool) config('mail.enabled', false);
    }
}
