<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی‌های مدیریت دسته، برچسب، اسلایدر و رسانه.
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند (تا تغییر دستی مدیر نپرد)،
 * پس برای دیتابیس فعلی یک مسیر امن و ایدمپوتنت لازم است. این کد فقط «اضافه» می‌کند
 * و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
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
            'categories.create' => self::EDITORS,
            'categories.update' => self::EDITORS,
            'categories.delete' => self::EDITORS,
            'categories.restore' => self::EDITORS,
            // حذف دائمی دسته فقط مدیر کل
            'categories.force_delete' => ['super_admin'],

            'tags.view' => self::EDITORS,
            'tags.create' => self::EDITORS,
            'tags.update' => self::EDITORS,
            'tags.delete' => self::EDITORS,
            'tags.merge' => self::EDITORS,

            'slider.view' => self::EDITORS,
            'slider.create' => self::EDITORS,
            'slider.update' => self::EDITORS,
            'slider.delete' => self::EDITORS,

            // خبرنگار برای تصویر خبر خودش آپلود می‌کند؛ policy او را به رسانه‌های خودش محدود می‌کند
            'media.view' => ['reporter', ...self::EDITORS],
            'media.create' => ['reporter', ...self::EDITORS],
            'media.update' => ['reporter', ...self::EDITORS],
            'media.delete' => self::EDITORS,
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
     * فقط دسترسی‌های کاملاً جدید برداشته می‌شوند؛ categories.create/update/delete از قبل وجود داشتند و دست نمی‌خورند.
     */
    public function down(): void
    {
        $new = array_filter(
            array_keys($this->grants()),
            fn (string $name): bool => ! in_array($name, ['categories.create', 'categories.update', 'categories.delete'], true),
        );

        Permission::query()->whereIn('name', $new)->where('guard_name', self::GUARD)->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
