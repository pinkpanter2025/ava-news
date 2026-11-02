<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی‌های نظرها (پاسخ)، نظرسنجی، پیام‌های تماس، صفحات، منوها، خبرنامه و تبلیغات.
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند، پس برای دیتابیس فعلی یک مسیر امن و
 * ایدمپوتنت لازم است. این کد فقط «اضافه» می‌کند و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    /** نقش‌های «دبیر به بالا» (همه کسانی که news.publish دارند) */
    private const EDITORS = ['editor', 'chief_editor', 'super_admin'];

    /**
     * دسترسی => نقش‌هایی که باید آن را بگیرند.
     *
     * @return array<string, list<string>>
     */
    private function grants(): array
    {
        return [
            // comments.delete از قبل برای سردبیر بود؛ طبق قرارداد «حذف نظر: دبیر به بالا» به دبیر هم داده می‌شود
            'comments.reply' => self::EDITORS,
            'comments.delete' => self::EDITORS,

            'polls.view' => self::EDITORS,
            'polls.create' => self::EDITORS,
            'polls.update' => self::EDITORS,
            'polls.delete' => self::EDITORS,

            'contact_messages.view' => self::EDITORS,
            'contact_messages.reply' => self::EDITORS,
            // پیام تماس حذف نرم ندارد و حذفش برگشت‌ناپذیر است؛ فقط مدیر کل
            'contact_messages.delete' => ['super_admin'],

            'pages.view' => self::EDITORS,
            'pages.create' => self::EDITORS,
            'pages.update' => self::EDITORS,
            'pages.delete' => self::EDITORS,
            'pages.restore' => self::EDITORS,

            'menus.view' => self::EDITORS,
            'menus.update' => self::EDITORS,

            'newsletter.view' => self::EDITORS,
            'newsletter.create' => self::EDITORS,
            'newsletter.delete' => self::EDITORS,
            'newsletter.export' => self::EDITORS,

            // تبلیغ کدی جدا از این دسترسی‌ها و فقط برای نقش مدیر کل است (AdSlotPolicy)
            'ads.view' => self::EDITORS,
            'ads.update' => self::EDITORS,
        ];
    }

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($this->grants() as $permissionName => $roleNames) {
            $permission = Permission::findOrCreate($permissionName, self::GUARD);

            foreach ($roleNames as $roleName) {
                // نقشی که هنوز ساخته نشده (دیتابیس تازه) رد می‌شود؛ seeder بعداً آن را می‌سازد
                $role = Role::query()->where('name', $roleName)->where('guard_name', self::GUARD)->first();

                if ($role !== null && ! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * فقط دسترسی‌های کاملاً جدید برداشته می‌شوند؛ comments.delete از قبل وجود داشت و دست نمی‌خورد.
     */
    public function down(): void
    {
        $new = array_filter(array_keys($this->grants()), fn (string $name): bool => $name !== 'comments.delete');

        Permission::query()->whereIn('name', $new)->where('guard_name', self::GUARD)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
