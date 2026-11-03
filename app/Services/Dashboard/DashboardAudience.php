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
        public bool $isSuperAdmin = false,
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
            isSuperAdmin: $user->hasRole('super_admin'),
        );
    }

    /** دسترسی نظرها؛ گارد درست را مدل User تعیین می‌کند (guard_name = web). مدیر کل همیشه دسترسی دارد. */
    private static function hasCommentsPermission(User $user): bool
    {
        return $user->hasRole('super_admin') || $user->can('comments.view');
    }

    /** دبیر به بالا: آمار کل، نمودارها و فهرست‌های روز را می‌بیند (خبرنگار فقط کارت‌ها، کارها و دسترسی سریع) */
    public function seesSiteWideStats(): bool
    {
        return ! $this->isAuthorScoped;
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
