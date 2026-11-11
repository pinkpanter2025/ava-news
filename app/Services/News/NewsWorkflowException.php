<?php

namespace App\Services\News;

use RuntimeException;

/** خطای گردش کار خبر؛ پیام فارسی و قابل نمایش مستقیم به کاربر پنل است */
class NewsWorkflowException extends RuntimeException
{
    /** کد خطای «بدون تصویر اصلی»؛ برای تشخیص برنامه‌نویسی (مثلاً در دستور زمان‌بندی) بدون مقایسه متن فارسی */
    public const CODE_MISSING_IMAGE = 1;

    public static function forbidden(): self
    {
        return new self('شما اجازه انجام این کار را ندارید.');
    }

    public static function missingFeaturedImage(): self
    {
        return new self('انتشار یا زمان‌بندی خبر بدون تصویر اصلی ممکن نیست. ابتدا تصویر اصلی را آپلود کنید.', self::CODE_MISSING_IMAGE);
    }

    public static function cannotRemoveFeaturedImage(): self
    {
        return new self('تصویر اصلی خبر منتشرشده یا زمان‌بندی‌شده قابل حذف نیست. می‌توانید آن را با تصویر دیگری جایگزین کنید.');
    }

    public static function scheduleDateRequired(): self
    {
        return new self('برای خبر زمان‌بندی‌شده، تاریخ انتشار الزامی است و باید در آینده باشد.');
    }

    /** خبر زمان‌بندی‌شده‌ای که هنوز وقتش نرسیده یا قبلاً (توسط دستور دیگر) منتشر شده است */
    public static function notDueForPublish(): self
    {
        return new self('این خبر دیگر در انتظار انتشار خودکار نیست.');
    }

    /** قفل «متن خام منبع»: تا بازنویسی (هوش مصنوعی یا دبیر) هیچ راهی برای انتشار یا زمان‌بندی نیست */
    public static function rawSource(): self
    {
        return new self('این خبر متن خام منبع است و باید بازنویسی شود.');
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
