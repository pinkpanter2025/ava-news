<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * مهاجرت «داده» برای دسترسی‌های ابزارها: قیمت بازار، RSS، هوش مصنوعی، بهینه‌ساز سئو و ریدایرکت.
 *
 * چرا migration: seeder دسترسی نقش‌های موجود را عمداً بازنویسی نمی‌کند، پس برای دیتابیس فعلی یک مسیر امن و
 * ایدمپوتنت لازم است. فقط «اضافه» می‌کند و هیچ دسترسی یا نقشی را پاک یا جایگزین نمی‌کند.
 */
return new class extends Migration
{
    private const GUARD = 'web';

    /** دبیر به بالا */
    private const EDITORS = ['editor', 'chief_editor', 'super_admin'];

    /** سردبیر و مدیر کل */
    private const CHIEFS = ['chief_editor', 'super_admin'];

    /**
     * @return array<string, list<string>> دسترسی => نقش‌هایی که باید آن را بگیرند
     */
    private function grants(): array
    {
        return [
            'prices.view' => self::EDITORS,
            'prices.update' => self::EDITORS,
            'rss.view' => self::CHIEFS,
            'rss.manage' => self::CHIEFS,
            // کلید API و هزینه‌ها: فقط مدیر کل
            'ai.manage' => ['super_admin'],
            'seo.view' => self::EDITORS,
            'seo.recalculate' => self::EDITORS,
            'redirects.view' => self::EDITORS,
            'redirects.manage' => self::EDITORS,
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

    /** مطابق قانون حفظ داده، دسترسی ساخته‌شده پاک نمی‌شود */
    public function down(): void
    {
        //
    }
};
