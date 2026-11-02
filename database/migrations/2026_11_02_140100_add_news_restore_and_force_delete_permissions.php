<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی‌های سطل بازیافت اخبار.
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند (تا تغییر دستی مدیر نپرد)،
 * پس برای اعمال روی دیتابیس فعلی یک مسیر امن و یک‌باره لازم است. این کد فقط «اضافه» می‌کند
 * و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    /** دسترسی جدید => نقش‌هایی که باید آن را بگیرند (مدیر کل بالاتر از همه است) */
    private const GRANTS = [
        // دبیر به بالا: حذف نرم و بازگردانی از سطل بازیافت
        'news.delete' => ['editor', 'chief_editor', 'super_admin'],
        'news.restore' => ['editor', 'chief_editor', 'super_admin'],
        // حذف دائمی فقط مدیر کل
        'news.force_delete' => ['super_admin'],
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::GRANTS as $permissionName => $roleNames) {
            $permission = Permission::findOrCreate($permissionName, self::GUARD);

            foreach ($roleNames as $roleName) {
                // نقشی که هنوز ساخته نشده (مثلاً دیتابیس تازه) رد می‌شود؛ seeder بعداً آن را می‌سازد
                $role = Role::query()->where('name', $roleName)->where('guard_name', self::GUARD)->first();

                if ($role !== null && ! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /**
     * فقط دو دسترسی کاملاً جدید برداشته می‌شود؛ news.delete از قبل وجود داشت و دست نمی‌خورد.
     */
    public function down(): void
    {
        foreach (['news.restore', 'news.force_delete'] as $permissionName) {
            Permission::query()->where('name', $permissionName)->where('guard_name', self::GUARD)->delete();
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
