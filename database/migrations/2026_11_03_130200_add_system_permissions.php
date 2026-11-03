<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی‌های بخش سیستم: مدیریت ویژگی‌ها و لاگ فعالیت (سردبیر و مدیر کل)،
 * نقش‌ها و حافظه/بکاپ (فقط مدیر کل).
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند، پس برای دیتابیس فعلی یک مسیر امن و
 * ایدمپوتنت لازم است. فقط «اضافه» می‌کند و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const CHIEFS = ['chief_editor', 'super_admin'];

    /** @return array<string, list<string>> */
    private function grants(): array
    {
        return [
            'features.manage' => self::CHIEFS,
            'activity.view' => self::CHIEFS,
            // فقط مدیر کل: نقش‌ها و دسترسی‌ها، حافظه و بکاپ و ری‌استور
            'roles.manage' => ['super_admin'],
            'system.manage' => ['super_admin'],
        ];
    }

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach ($this->grants() as $permissionName => $roleNames) {
            $permission = Permission::findOrCreate($permissionName, self::GUARD);

            foreach ($roleNames as $roleName) {
                $role = Role::query()->where('name', $roleName)->where('guard_name', self::GUARD)->first();

                if ($role !== null && ! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** مطابق قانون حفظ داده، دسترسی ساخته‌شده پاک نمی‌شود */
    public function down(): void
    {
        //
    }
};
