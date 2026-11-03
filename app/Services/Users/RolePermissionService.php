<?php

namespace App\Services\Users;

use App\Models\User;
use App\Services\AdminActionException;
use App\Support\RoleLabels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * مشاهده و ویرایش دسترسی‌های هر نقش (فقط مدیر کل).
 *
 * قواعد: نقش super_admin هرگز ویرایش نمی‌شود (همیشه همه‌ی دسترسی‌ها را دارد)؛ دسترسی‌های «فقط مدیر کل» به نقش دیگر داده
 * نمی‌شود؛ نام دسترسی ناشناخته نادیده گرفته می‌شود (ورودی از مرورگر می‌آید).
 */
class RolePermissionService
{
    /** نام لاگ فعالیت */
    public const LOG_NAME = 'roles';

    /** دسترسی‌هایی که فقط مدیر کل دارد و در چک‌باکس نقش‌های دیگر نیامده است */
    public const SUPER_ONLY = ['ai.manage', 'roles.manage', 'system.manage'];

    /** @var array<string, string> برچسب فارسی بخش‌ها (پیشوند دسترسی) */
    private const GROUPS = [
        'news' => 'اخبار', 'comments' => 'نظرات', 'categories' => 'دسته‌ها', 'tags' => 'برچسب‌ها', 'slider' => 'اسلایدر',
        'media' => 'رسانه‌ها', 'polls' => 'نظرسنجی', 'contact_messages' => 'پیام‌های تماس', 'pages' => 'صفحات', 'menus' => 'منوها',
        'newsletter' => 'خبرنامه', 'ads' => 'تبلیغات', 'prices' => 'قیمت بازار', 'rss' => 'RSS', 'ai' => 'هوش مصنوعی',
        'seo' => 'سئو', 'redirects' => 'ریدایرکت‌ها', 'features' => 'ویژگی‌ها', 'activity' => 'لاگ فعالیت', 'roles' => 'نقش‌ها',
        'system' => 'سیستم', 'settings' => 'تنظیمات', 'users' => 'کاربران',
    ];

    /** @var array<string, string> برچسب فارسی عملیات (پسوند دسترسی) */
    private const ACTIONS = [
        'view' => 'مشاهده', 'create' => 'ساخت', 'update' => 'ویرایش', 'delete' => 'حذف', 'publish' => 'انتشار',
        'restore' => 'بازیابی', 'force_delete' => 'حذف دائمی', 'approve' => 'تأیید', 'reply' => 'پاسخ', 'merge' => 'ادغام',
        'export' => 'خروجی', 'send' => 'ارسال', 'recalculate' => 'محاسبه دوباره', 'manage' => 'مدیریت',
    ];

    /**
     * نقش‌های قابل ویرایش (کلید => برچسب): همه جز super_admin.
     *
     * @return array<string, string>
     */
    public function editableRoles(): array
    {
        $existing = Role::query()->where('guard_name', 'web')->pluck('name')->all();

        // ترتیب ثابت و خوانا (خبرنگار تا عضو سایت)، بعد هر نقش دیگری که بعداً اضافه شده باشد
        $ordered = array_values(array_unique([...array_intersect(array_keys(RoleLabels::LABELS), $existing), ...$existing]));

        $roles = [];
        foreach ($ordered as $name) {
            if ($name !== RoleLabels::SUPER_ADMIN) {
                $roles[$name] = RoleLabels::label($name);
            }
        }

        return $roles;
    }

    /**
     * فهرست دسترسی‌های قابل تخصیص، گروه‌بندی‌شده (برچسب گروه => [نام دسترسی => برچسب فارسی]).
     *
     * @return array<string, array<string, string>>
     */
    public function catalog(): array
    {
        $groups = [];

        foreach (Permission::query()->where('guard_name', 'web')->orderBy('name')->pluck('name') as $name) {
            if (in_array($name, self::SUPER_ONLY, true)) {
                continue;
            }

            [$prefix, $action] = array_pad(explode('.', $name, 2), 2, '');
            $groups[self::GROUPS[$prefix] ?? $prefix][$name] = self::ACTIONS[$action] ?? $action;
        }

        return $groups;
    }

    /**
     * دسترسی‌های فعلی یک نقش (فقط موارد قابل تخصیص).
     *
     * @return list<string>
     */
    public function permissionsOf(string $roleName): array
    {
        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();

        if ($role === null) {
            return [];
        }

        return array_values(array_diff($role->permissions()->pluck('name')->all(), self::SUPER_ONLY));
    }

    /**
     * ذخیره‌ی دسترسی‌های یک نقش.
     *
     * @param  list<string>  $permissions
     * @return array{added: list<string>, removed: list<string>}
     *
     * @throws AdminActionException
     */
    public function sync(string $roleName, array $permissions, User $actor): array
    {
        if (! Gate::forUser($actor)->allows('manage', Role::class)) {
            throw new AdminActionException('فقط مدیر کل می‌تواند دسترسی نقش‌ها را تغییر دهد.');
        }

        if ($roleName === RoleLabels::SUPER_ADMIN) {
            throw new AdminActionException('دسترسی‌های مدیر کل قابل ویرایش نیست.');
        }

        $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
        if ($role === null) {
            throw new AdminActionException('نقش پیدا نشد.');
        }

        // فقط نام‌های موجود و قابل تخصیص؛ هر چیز دیگر از ورودی کنار گذاشته می‌شود
        $assignable = Permission::query()->where('guard_name', 'web')->whereNotIn('name', self::SUPER_ONLY)->pluck('name')->all();
        $wanted = array_values(array_intersect(array_unique($permissions), $assignable));

        $current = $this->permissionsOf($roleName);
        $added = array_values(array_diff($wanted, $current));
        $removed = array_values(array_diff($current, $wanted));

        if ($added === [] && $removed === []) {
            return ['added' => [], 'removed' => []];
        }

        DB::transaction(function () use ($role, $wanted): void {
            // دسترسی‌های «فقط مدیر کل» اگر (دستی) روی نقش باشند حفظ می‌شوند؛ این صفحه آن‌ها را نه می‌دهد نه می‌گیرد
            $kept = $role->permissions()->whereIn('name', self::SUPER_ONLY)->pluck('name')->all();
            $role->syncPermissions([...$wanted, ...$kept]);
        });

        activity(self::LOG_NAME)
            ->causedBy($actor)
            ->event('permissions_changed')
            ->withProperties(['role' => $roleName, 'added' => $added, 'removed' => $removed])
            ->log('تغییر دسترسی‌های نقش '.RoleLabels::label($roleName));

        return ['added' => $added, 'removed' => $removed];
    }
}
