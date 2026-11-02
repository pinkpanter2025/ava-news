<?php

namespace App\Services\News;

use RuntimeException;

/** خطای گردش کار خبر؛ پیام فارسی و قابل نمایش مستقیم به کاربر پنل است */
class NewsWorkflowException extends RuntimeException
{
    public static function forbidden(): self
    {
        return new self('شما اجازه انجام این کار را ندارید.');
    }

    public static function missingFeaturedImage(): self
    {
        return new self('انتشار یا زمان‌بندی خبر بدون تصویر اصلی ممکن نیست. ابتدا تصویر اصلی را آپلود کنید.');
    }

    public static function alreadyPublished(): self
    {
        return new self('این خبر قبلاً منتشر شده است.');
    }

    public static function alreadyRejected(): self
    {
        return new self('این خبر قبلاً رد شده است.');
    }

    public static function cannotSubmit(): self
    {
        return new self('فقط خبر پیش‌نویس یا ردشده برای بررسی ارسال می‌شود.');
    }

    public static function scheduleMustBeInFuture(): self
    {
        return new self('زمان انتشار باید در آینده باشد.');
    }

    public static function rejectReasonRequired(): self
    {
        return new self('نوشتن دلیل رد الزامی است.');
    }
}
