<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** نقش‌ها و دسترسی‌های پایه (فقط موارد ناموجود ساخته می‌شود) */
class RolesAndPermissionsSeeder extends Seeder
{
    private const GUARD = 'web';

    /** دسترسی‌های پایه */
    private const PERMISSIONS = [
        'news.view', 'news.create', 'news.update', 'news.delete', 'news.publish', 'news.restore', 'news.force_delete',
        'comments.view', 'comments.approve', 'comments.reply', 'comments.delete',
        'categories.view', 'categories.create', 'categories.update', 'categories.delete', 'categories.restore', 'categories.force_delete',
        'tags.view', 'tags.create', 'tags.update', 'tags.delete', 'tags.merge',
        'slider.view', 'slider.create', 'slider.update', 'slider.delete',
        'media.view', 'media.create', 'media.update', 'media.delete',
        'polls.view', 'polls.create', 'polls.update', 'polls.delete',
        'contact_messages.view', 'contact_messages.reply', 'contact_messages.delete',
        'pages.view', 'pages.create', 'pages.update', 'pages.delete', 'pages.restore',
        'menus.view', 'menus.update',
        'newsletter.view', 'newsletter.create', 'newsletter.delete', 'newsletter.export', 'newsletter.send',
        'ads.view', 'ads.update',
        'prices.view', 'prices.update',
        'rss.view', 'rss.manage',
        'ai.manage',
        'features.manage', 'activity.view', 'roles.manage', 'system.manage',
        'seo.view', 'seo.recalculate',
        'redirects.view', 'redirects.manage',
        'settings.view', 'settings.update',
        'users.view', 'users.create', 'users.update', 'users.delete',
    ];

    /**
     * دسترسی هر نقش در ساخت اولیه (سلسله‌مراتبی: هر نقش بالاتر، دسترسی‌های پایین‌تر را هم دارد).
     * member عمداً خالی است (دسترسی پنل ندارد) و super_admin همه را می‌گیرد.
     *
     * @return array<string, list<string>>
     */
    private function initialPermissionsByRole(): array
    {
        // خبرنگار برای تصویر خبر خودش آپلود می‌کند (policy رسانه او را به رسانه‌های خودش محدود می‌کند)
        $reporter = ['news.view', 'news.create', 'news.update', 'media.view', 'media.create', 'media.update'];
        // دبیر: مدیریت دسته، برچسب، اسلایدر، رسانه، نظرها، نظرسنجی، پیام تماس، صفحات، منوها، خبرنامه و تبلیغ تصویری
        // (حذف دائمی دسته، حذف پیام تماس و تبلیغ کدی فقط مدیر کل)
        $editor = [
            ...$reporter,
            'news.publish', 'news.delete', 'news.restore', 'comments.view', 'comments.approve',
            'categories.view', 'categories.create', 'categories.update', 'categories.delete', 'categories.restore',
            'tags.view', 'tags.create', 'tags.update', 'tags.delete', 'tags.merge',
            'slider.view', 'slider.create', 'slider.update', 'slider.delete',
            'media.delete',
            'comments.reply', 'comments.delete',
            'polls.view', 'polls.create', 'polls.update', 'polls.delete',
            'contact_messages.view', 'contact_messages.reply',
            'pages.view', 'pages.create', 'pages.update', 'pages.delete', 'pages.restore',
            'menus.view', 'menus.update',
            'newsletter.view', 'newsletter.create', 'newsletter.delete', 'newsletter.export', 'newsletter.send',
            'ads.view', 'ads.update',
            'prices.view', 'prices.update',
            'seo.view', 'seo.recalculate',
            'redirects.view', 'redirects.manage',
        ];
        // سردبیر: مدیریت RSS؛ هوش مصنوعی (کلید API و هزینه) فقط مدیر کل
        $chiefEditor = [
            ...$editor,
            'rss.view', 'rss.manage',
            'features.manage', 'activity.view',
            'settings.view', 'users.view',
        ];

        return [
            'member' => [],
            'reporter' => $reporter,
            'editor' => $editor,
            'chief_editor' => $chiefEditor,
            'super_admin' => self::PERMISSIONS,
        ];
    }

    public function run(): void
    {
        // کش دسترسی‌ها پاک شود تا تغییرات همین اجرا بلافاصله دیده شود
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, self::GUARD);
        }

        foreach ($this->initialPermissionsByRole() as $roleName => $permissions) {
            $role = Role::findOrCreate($roleName, self::GUARD);

            // فقط در ساخت اولیه دسترسی می‌دهیم تا تغییرات دستی مدیر بازنویسی نشود
            if ($role->wasRecentlyCreated) {
                $role->syncPermissions($permissions);
            }
        }
    }
}
