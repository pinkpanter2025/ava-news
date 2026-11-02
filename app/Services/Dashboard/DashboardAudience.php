<?php

namespace App\Services\Dashboard;

use App\Models\User;

/**
 * مخاطب داشبورد: تعیین می‌کند کاربر چه چیزی را ببیند.
 * چرا یک شیء جدا: قواعد دسترسی در یک نقطه می‌ماند و هم ویجت‌ها هم سرویس آمار از آن استفاده می‌کنند.
 */
final readonly class DashboardAudience
{
    /** نقش‌هایی که آمار کل و بخش‌های محرمانه را می‌بینند */
    private const CONFIDENTIAL_ROLES = ['chief_editor', 'super_admin'];

    /** نقش‌هایی که آمار کل (نه فقط خبرهای خودشان) را می‌بینند */
    private const GLOBAL_ROLES = ['editor', 'chief_editor', 'super_admin'];

    private function __construct(
        public ?int $userId,
        public bool $isAuthorScoped,
        public bool $canSeeConfidential,
        public bool $canSeeComments,
    ) {}

    public static function for(?User $user): self
    {
        if ($user === null) {
            return new self(null, true, false, false);
        }

        // خبرنگار فقط وقتی محدود می‌شود که نقش بالاتری نداشته باشد
        $isAuthorScoped = ! $user->hasAnyRole(self::GLOBAL_ROLES);

        return new self(
            userId: (int) $user->getKey(),
            isAuthorScoped: $isAuthorScoped,
            canSeeConfidential: $user->hasAnyRole(self::CONFIDENTIAL_ROLES),
            canSeeComments: ! $isAuthorScoped && self::hasCommentsPermission($user),
        );
    }

    /**
     * دسترسی نظرها؛ نقش‌ها و دسترسی‌ها روی گارد web ساخته شده‌اند ولی پنل با گارد admin کار می‌کند،
     * پس گارد صریح داده می‌شود (can() به گارد جاری وابسته است). مدیر کل همیشه دسترسی دارد.
     */
    private static function hasCommentsPermission(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->checkPermissionTo('comments.view', 'web');
    }

    /** شناسه نویسنده برای فیلتر کوئری؛ null یعنی بدون محدودیت. کاربر ناشناس به شناسه ۰ می‌رسد تا چیزی نبیند */
    public function authorId(): ?int
    {
        return $this->isAuthorScoped ? ($this->userId ?? 0) : null;
    }

    /** بخش کلید کش: آمار کل مشترک است، آمار خبرنگار به شناسه خودش وابسته است تا نشت نکند */
    public function cacheScope(): string
    {
        return $this->isAuthorScoped ? 'author-'.($this->userId ?? 0) : 'all';
    }
}
