<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

/**
 * کاربر سیستمی «تحریریه آوا نیوز»: نویسنده‌ی خبرهای تولیدشده‌ی خودکار.
 *
 * بدون امکان ورود: رمزش تصادفی و ناشناخته است، is_system=true ورود رمزی، passkey و پنل را می‌بندد
 * (FortifyServiceProvider و canAccessPanel). نقش «دبیر» را دارد تا بتواند خبر بسازد. اجرای دوباره چیزی را عوض نمی‌کند.
 */
class EditorialUserSeeder extends Seeder
{
    public const EMAIL = 'editorial@avanews.invalid';

    public const USERNAME = 'avanews-editorial';

    public function run(): void
    {
        $user = User::query()->where('email', self::EMAIL)->first();
        if ($user !== null) {
            return;
        }

        $user = new User([
            'name' => 'تحریریه آوا نیوز',
            'username' => self::USERNAME,
            'email' => self::EMAIL,
            'password' => Hash::make(Str::random(64)),
            'is_active' => true,
        ]);
        $user->forceFill(['is_system' => true, 'email_verified_at' => now()])->save();

        if (Role::query()->where('name', 'editor')->where('guard_name', 'web')->exists()) {
            $user->assignRole('editor');
        }
    }
}
