<?php

namespace App\Support;

/** برچسب فارسی نقش‌ها (نام انگلیسی نقش در دیتابیس و دسترسی‌ها ثابت می‌ماند) */
final class RoleLabels
{
    public const SUPER_ADMIN = 'super_admin';

    public const MEMBER = 'member';

    /** @var array<string, string> */
    public const LABELS = [
        'reporter' => 'خبرنگار',
        'editor' => 'دبیر',
        'chief_editor' => 'سردبیر',
        'super_admin' => 'مدیر کل',
        'member' => 'عضو سایت',
    ];

    public static function label(string $role): string
    {
        return self::LABELS[$role] ?? $role;
    }

    /**
     * نقش‌های کارکنان پنل (کلید => برچسب)؛ همان فهرست config('admin.staff_roles').
     *
     * @return array<string, string>
     */
    public static function staffOptions(): array
    {
        $options = [];

        /** @var list<string> $roles */
        $roles = config('admin.staff_roles', []);
        foreach ($roles as $role) {
            $options[$role] = self::label($role);
        }

        return $options;
    }
}
