<?php

namespace Tests\Feature\Console;

use App\Console\Concerns\ValidatesUsername;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    /** مقدار آزمایشی بی‌اهمیت، فقط برای تست */
    private const TEST_PASSWORD = 'test-only-password-123';

    public function test_it_creates_a_super_admin_with_hashed_password(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $this->artisan('ava:create-admin')
            ->expectsQuestion('Name', 'مدیر آزمایشی')
            ->expectsQuestion('Username', 'Chief.Admin')
            ->expectsQuestion('Email', 'admin-test@example.com')
            ->expectsQuestion('Password (at least 12 characters)', self::TEST_PASSWORD)
            ->expectsQuestion('Confirm password', self::TEST_PASSWORD)
            ->expectsOutputToContain('admin-test@example.com')
            ->assertSuccessful();

        $user = User::where('email', 'admin-test@example.com')->firstOrFail();

        // نام کاربری با حروف کوچک ذخیره می‌شود
        $this->assertSame('chief.admin', $user->username);
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->hasRole('super_admin'));
        $this->assertNotSame(self::TEST_PASSWORD, $user->password);
        $this->assertTrue(Hash::check(self::TEST_PASSWORD, $user->password));
    }

    public function test_it_rejects_invalid_and_duplicate_usernames(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);
        User::factory()->create(['username' => 'taken_name']);

        foreach (['ab', 'bad name', 'has@sign', 'TAKEN_NAME'] as $invalidUsername) {
            $this->assertNotNull($this->usernameValidationError($invalidUsername), $invalidUsername);
        }

        $this->assertNull($this->usernameValidationError('free.name_1'));
    }

    /** همان اعتبارسنجی که دستور در سؤال Username استفاده می‌کند (trait مشترک دو دستور) */
    private function usernameValidationError(string $value): ?string
    {
        $command = new class
        {
            use ValidatesUsername {
                usernameError as public;
            }
        };

        return $command->usernameError($value);
    }

    public function test_it_fails_with_clear_message_when_role_is_missing(): void
    {
        $this->artisan('ava:create-admin')
            ->expectsOutputToContain('db:seed')
            ->assertFailed();

        $this->assertDatabaseCount('users', 0);
    }

    public function test_super_admin_passes_any_permission_check_via_gate(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $admin = User::factory()->create()->assignRole('super_admin');
        $member = User::factory()->create()->assignRole('member');

        $this->assertTrue($admin->can('permission-that-does-not-exist-yet'));
        $this->assertFalse($member->can('news.view'));
    }
}
