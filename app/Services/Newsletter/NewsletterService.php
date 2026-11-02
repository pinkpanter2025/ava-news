<?php

namespace App\Services\Newsletter;

use App\Models\NewsletterSubscriber;
use App\Models\User;
use App\Services\AdminActionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;

/**
 * افزودن و حذف دستی مشترکین خبرنامه از پنل.
 *
 * چرا حذف واقعی: جدول حذف نرم ندارد؛ لغو اشتراک (unsubscribed_at) راه ملایم‌تر است و برای حذف داده‌ی شخصی
 * بنا به درخواست خود کاربر، حذف واقعی لازم است. هر دو عمل در لاگ فعالیت می‌آیند، ولی با ایمیل ماسک‌شده
 * (داده شخصی کامل در لاگ نمی‌ماند).
 */
class NewsletterService
{
    /** نام لاگ فعالیت‌های خبرنامه */
    public const LOG_NAME = 'newsletter';

    /**
     * افزودن دستی: ایمیل تأییدشده فرض می‌شود (مدیر خودش وارد کرده، پس نیازی به تأیید دو مرحله‌ای نیست).
     *
     * @throws AdminActionException
     */
    public function add(string $email, User $actor): NewsletterSubscriber
    {
        if (! Gate::forUser($actor)->allows('create', NewsletterSubscriber::class)) {
            throw new AdminActionException('شما اجازه افزودن مشترک را ندارید.');
        }

        $normalized = self::normalizeEmail($email);

        if (Validator::make(['email' => $normalized], ['email' => ['required', 'email:rfc', 'max:254']])->fails()) {
            throw new AdminActionException('ایمیل واردشده معتبر نیست.');
        }

        if (NewsletterSubscriber::query()->where('email', $normalized)->exists()) {
            throw new AdminActionException(self::duplicateMessage());
        }

        $subscriber = DB::transaction(function () use ($normalized): NewsletterSubscriber {
            $subscriber = new NewsletterSubscriber;
            $subscriber->email = $normalized;
            $subscriber->confirmed_at = now();
            $subscriber->save();

            return $subscriber;
        });

        activity(self::LOG_NAME)
            ->performedOn($subscriber)
            ->causedBy($actor)
            ->event('created')
            ->withProperties(['email' => self::maskEmail($normalized)])
            ->log('افزودن دستی مشترک خبرنامه');

        return $subscriber;
    }

    /**
     * حذف واقعی مشترک.
     *
     * @throws AdminActionException
     */
    public function delete(NewsletterSubscriber $subscriber, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('delete', $subscriber)) {
            throw new AdminActionException('شما اجازه حذف مشترک را ندارید.');
        }

        $masked = self::maskEmail($subscriber->email);

        if (! $subscriber->delete()) {
            throw new AdminActionException('حذف مشترک انجام نشد.');
        }

        activity(self::LOG_NAME)
            ->causedBy($actor)
            ->event('deleted')
            ->withProperties(['email' => $masked])
            ->log('حذف مشترک خبرنامه');
    }

    /**
     * آمار سرتیتر با یک کوئری: کل، تأییدشده، لغوشده.
     *
     * @return array{total: int, confirmed: int, unsubscribed: int}
     */
    public function stats(): array
    {
        $row = NewsletterSubscriber::query()
            ->toBase()
            ->selectRaw('count(*) as total, coalesce(sum(confirmed_at is not null), 0) as confirmed, coalesce(sum(unsubscribed_at is not null), 0) as unsubscribed')
            ->first();

        return [
            'total' => (int) ($row->total ?? 0),
            'confirmed' => (int) ($row->confirmed ?? 0),
            'unsubscribed' => (int) ($row->unsubscribed ?? 0),
        ];
    }

    /** ایمیل یکدست: فاصله‌های کناری حذف و حروف کوچک (یکتایی نباید به بزرگی حروف وابسته باشد) */
    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** پیام یکسان خطای ایمیل تکراری (فرم و سرور) */
    public static function duplicateMessage(): string
    {
        return 'این ایمیل قبلاً در فهرست خبرنامه ثبت شده است.';
    }

    /** ماسک ایمیل برای لاگ: حرف اول و دامنه می‌ماند (a***@example.com) */
    public static function maskEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***'.($domain !== '' ? '@'.$domain : '');
    }
}
