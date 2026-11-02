<?php

namespace App\Policies;

use App\Enums\NewsStatus;
use App\Models\News;
use App\Models\User;

/**
 * سطح دسترسی اخبار.
 *
 * دو لایه: ۱) دسترسی spatie (news.view و ...) که نقش‌ها می‌گیرند؛
 * ۲) قانون مالکیت و وضعیت برای خبرنگار (فقط خبر خودش، فقط در پیش‌نویس/ردشده).
 * «دبیر به بالا» یعنی کسی که news.publish دارد؛ مدیر کل هم با Gate::before همه چیز را دارد.
 * چرا بر پایه news.publish و نه نام نقش: اگر مدیر دسترسی نقشی را عوض کرد، رفتار خودکار هماهنگ می‌ماند.
 */
class NewsPolicy
{
    /** وضعیت‌هایی که خبرنگار اجازه ویرایش یا ارسال خبر خودش را در آن‌ها دارد */
    private const REPORTER_EDITABLE = [NewsStatus::Draft, NewsStatus::Rejected];

    /** آیا کاربر دبیر یا بالاتر است (همه خبرها را می‌بیند و منتشر می‌کند)؟ */
    public static function managesAll(User $user): bool
    {
        return $user->can('news.publish');
    }

    public function viewAny(User $user): bool
    {
        return $user->can('news.view');
    }

    public function view(User $user, News $news): bool
    {
        if (! $user->can('news.view')) {
            return false;
        }

        // سطل بازیافت فقط برای کسی که حق بازگردانی دارد دیده می‌شود
        if ($news->trashed() && ! $user->can('news.restore')) {
            return false;
        }

        return self::managesAll($user) || $this->owns($user, $news);
    }

    public function create(User $user): bool
    {
        return $user->can('news.create');
    }

    public function update(User $user, News $news): bool
    {
        if ($news->trashed() || ! $user->can('news.update')) {
            return false;
        }

        return self::managesAll($user)
            || ($this->owns($user, $news) && in_array($news->status, self::REPORTER_EDITABLE, true));
    }

    public function delete(User $user, News $news): bool
    {
        if ($news->trashed() || ! $user->can('news.delete')) {
            return false;
        }

        return self::managesAll($user)
            || ($this->owns($user, $news) && $news->status === NewsStatus::Draft);
    }

    public function restore(User $user, News $news): bool
    {
        return $user->can('news.restore');
    }

    public function forceDelete(User $user, News $news): bool
    {
        return $user->can('news.force_delete');
    }

    public function deleteAny(User $user): bool
    {
        return $user->can('news.delete');
    }

    public function restoreAny(User $user): bool
    {
        return $user->can('news.restore');
    }

    public function forceDeleteAny(User $user): bool
    {
        return $user->can('news.force_delete');
    }

    /** انتشار و زمان‌بندی */
    public function publish(User $user, News $news): bool
    {
        return ! $news->trashed() && $user->can('news.publish');
    }

    public function reject(User $user, News $news): bool
    {
        return ! $news->trashed() && $user->can('news.publish');
    }

    /** تمدید یا پایان خبر فوری: دبیر به بالا، روی خبر حذف‌نشده */
    public function manageBreaking(User $user, News $news): bool
    {
        return ! $news->trashed() && self::managesAll($user);
    }

    /**
     * بازگردانی یک نسخه قدیمی تاریخچه: فقط دبیر به بالا و فقط روی خبر حذف‌نشده‌ای که می‌تواند ویرایش کند.
     * چرا سخت‌گیرتر از ویرایش: خبرنگار فقط پیش‌نویس خودش را ویرایش می‌کند ولی بازگردانی متن خبر دیگران/منتشرشده کار دبیر است.
     */
    public function restoreRevision(User $user, News $news): bool
    {
        return ! $news->trashed() && $user->can('news.update') && self::managesAll($user);
    }

    /** ارسال برای بررسی: فقط نویسنده خبر، فقط از پیش‌نویس یا ردشده */
    public function submit(User $user, News $news): bool
    {
        return ! $news->trashed()
            && $user->can('news.update')
            && $this->owns($user, $news)
            && in_array($news->status, self::REPORTER_EDITABLE, true);
    }

    private function owns(User $user, News $news): bool
    {
        return $news->author_id !== null && $news->author_id === $user->getKey();
    }
}
