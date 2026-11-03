<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی ارسال خبرنامه (newsletter.send) برای دبیر به بالا.
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند، پس برای دیتابیس فعلی یک مسیر امن و
 * ایدمپوتنت لازم است. فقط «اضافه» می‌کند و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    private const PERMISSION = 'newsletter.send';

    /** نقش‌های «دبیر به بالا» */
    private const EDITORS = ['editor', 'chief_editor', 'super_admin'];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate(self::PERMISSION, self::GUARD);

        foreach (self::EDITORS as $roleName) {
            // نقشی که هنوز ساخته نشده (دیتابیس تازه) رد می‌شود؛ seeder بعداً آن را می‌سازد
            $role = Role::query()->where('name', $roleName)->where('guard_name', self::GUARD)->first();

            if ($role !== null && ! $role->hasPermissionTo($permission)) {
                $role->givePermissionTo($permission);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    /** مطابق قانون حفظ داده، دسترسی ساخته‌شده پاک نمی‌شود (برگشت‌دادن دسترسی بی‌ضرر است و داده‌ای از بین نمی‌رود) */
    public function down(): void
    {
        //
    }
};
