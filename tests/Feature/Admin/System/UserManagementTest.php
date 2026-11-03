<?php

namespace Tests\Feature\Admin\System;

use App\Enums\NewsStatus;
use App\Filament\Resources\Users\MemberUserResource;
use App\Filament\Resources\Users\Pages\ManageMemberUsers;
use App\Filament\Resources\Users\Pages\ManageStaffUsers;
use App\Filament\Resources\Users\StaffUserResource;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Users\UserService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Tests\Feature\Admin\InteractsWithAdminPanel;
use Tests\Feature\Admin\News\BuildsNews;
use Tests\TestCase;

/** کاربران پنل و اعضای سایت: دسترسی مدیر کل، قواعد ویرایش خود و آخرین مدیر کل، رمز موقت */
class UserManagementTest extends TestCase
{
    use BuildsNews;
    use InteractsWithAdminPanel;
    use RefreshDatabase;

    private const PASSWORD = 'Temp-Pass-12345';

    protected function setUp(): void
    {
        parent::setUp();

        $this->setUpNews();
    }

    private function service(): UserService
    {
        return app(UserService::class);
    }

    /** @return array<string, mixed> */
    private function staffData(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'کارمند جدید',
            'username' => 'New.Staff',
            'email' => 'Staff@Example.com',
            'role' => 'editor',
            'password' => self::PASSWORD,
            'is_active' => true,
        ];
    }

    private function member(string $email = 'member@example.com'): User
    {
        $member = User::factory()->create(['email' => $email]);
        $member->assignRole('member');

        return $member;
    }

    private function expectRejected(callable $callback, string $reason): void
    {
        try {
            $callback();
            $this->fail("باید رد می‌شد: {$reason}");
        } catch (AdminActionException $exception) {
            $this->assertNotSame('', $exception->getMessage(), $reason);
        }
    }

    // ---- دسترسی ----

    public function test_only_super_admin_opens_the_user_pages(): void
    {
        foreach (['super_admin' => true, 'chief_editor' => false, 'editor' => false, 'reporter' => false] as $role => $allowed) {
            $this->actingAs($this->makePanelUser($role), 'admin');

            foreach ([StaffUserResource::getUrl(), MemberUserResource::getUrl()] as $url) {
                $response = $this->get($url);
                $allowed ? $response->assertOk() : $response->assertForbidden();
            }
        }
    }

    public function test_staff_and_member_lists_are_separate(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $editor = $this->makePanelUser('editor');
        $member = $this->member();
        $roleless = User::factory()->create();
        $this->actingAs($admin, 'admin');

        Livewire::test(ManageStaffUsers::class)
            ->assertCanSeeTableRecords([$admin, $editor])
            ->assertCanNotSeeTableRecords([$member, $roleless]);

        Livewire::test(ManageMemberUsers::class)
            ->assertCanSeeTableRecords([$member, $roleless])
            ->assertCanNotSeeTableRecords([$admin, $editor]);
    }

    public function test_non_super_admin_cannot_use_the_service_even_with_users_permissions(): void
    {
        $chief = $this->makePanelUser('chief_editor');
        $chief->givePermissionTo(['users.create', 'users.update', 'users.delete']);

        $this->expectRejected(fn () => $this->service()->createStaff($this->staffData(), $chief), 'create');
        $target = $this->makePanelUser('reporter');
        $this->expectRejected(fn () => $this->service()->setTemporaryPassword($target, self::PASSWORD, $chief), 'password');
        $this->expectRejected(fn () => $this->service()->setActive($target, false, $chief), 'active');
        $this->expectRejected(fn () => $this->service()->delete($target, $chief), 'delete');
    }

    // ---- ساخت ----

    public function test_create_staff_normalizes_data_sets_role_and_marks_the_password_as_temporary(): void
    {
        $admin = $this->makePanelUser('super_admin');

        $user = $this->service()->createStaff($this->staffData(), $admin);

        $this->assertSame('new.staff', $user->username);
        $this->assertSame('staff@example.com', $user->email);
        $this->assertTrue($user->hasRole('editor'));
        $this->assertTrue($user->is_active);
        $this->assertTrue($user->must_change_password);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->password));
        $this->assertTrue($user->canAccessPanel(Filament::getPanel('admin')));
    }

    public function test_create_validation(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $this->service()->createStaff($this->staffData(), $admin);

        foreach ([
            'duplicate email' => ['email' => 'STAFF@example.com', 'username' => 'other.name'],
            'duplicate username' => ['email' => 'other@example.com', 'username' => 'NEW.staff'],
            'bad username' => ['email' => 'o2@example.com', 'username' => 'bad name!'],
            'short password' => ['email' => 'o3@example.com', 'username' => 'o3user', 'password' => 'short'],
            'member role' => ['email' => 'o4@example.com', 'username' => 'o4user', 'role' => 'member'],
            'unknown role' => ['email' => 'o5@example.com', 'username' => 'o5user', 'role' => 'god'],
            'empty role' => ['email' => 'o6@example.com', 'username' => 'o6user', 'role' => ''],
            'bad email' => ['email' => 'not-an-email', 'username' => 'o7user'],
            'empty name' => ['email' => 'o8@example.com', 'username' => 'o8user', 'name' => '   '],
        ] as $case => $override) {
            $this->expectRejected(fn () => $this->service()->createStaff($this->staffData($override), $admin), $case);
        }

        $this->assertSame(2, User::query()->count());
    }

    public function test_create_through_the_panel(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');

        Livewire::test(ManageStaffUsers::class)
            ->callAction(TestAction::make('create')->table(), $this->staffData(['role' => 'reporter']))
            ->assertHasNoActionErrors();

        $this->assertTrue(User::query()->where('username', 'new.staff')->firstOrFail()->hasRole('reporter'));

        Livewire::test(ManageStaffUsers::class)
            ->callAction(TestAction::make('create')->table(), $this->staffData(['password' => 'short', 'email' => 'x@example.com', 'username' => 'xuser']))
            ->assertHasActionErrors(['password']);
    }

    public function test_passwords_never_reach_the_activity_log(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $user = $this->service()->createStaff($this->staffData(), $admin);
        $this->service()->setTemporaryPassword($user, 'Another-Secret-9876', $admin);

        $logs = (string) json_encode(DB::table('activity_log')->where('log_name', 'users')->get()->all(), JSON_UNESCAPED_UNICODE);

        $this->assertStringNotContainsString(self::PASSWORD, $logs);
        $this->assertStringNotContainsString('Another-Secret', $logs);
        $this->assertStringContainsString('password_set', $logs);
        $this->assertStringContainsString('created', $logs);
    }

    // ---- ویرایش و قواعد ----

    public function test_update_changes_role_and_active_for_other_users(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $editor = $this->makePanelUser('editor');

        $this->service()->updateStaff($editor, ['name' => 'نام تازه', 'username' => 'renamed', 'email' => 'new@example.com', 'role' => 'chief_editor', 'is_active' => false], $admin);

        $fresh = $editor->fresh();
        $this->assertSame(['نام تازه', 'renamed', 'new@example.com', false], [$fresh?->name, $fresh?->username, $fresh?->email, $fresh?->is_active]);
        $this->assertTrue($fresh?->hasRole('chief_editor'));
        $this->assertFalse($fresh?->hasRole('editor'));
        $this->assertDatabaseHas('activity_log', ['log_name' => 'users', 'event' => 'updated']);
    }

    public function test_super_admin_cannot_change_own_role_or_active_state(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $other = $this->makePanelUser('super_admin');
        $data = ['name' => $admin->name, 'username' => 'self.edit', 'email' => $admin->email];

        $this->expectRejected(fn () => $this->service()->updateStaff($admin, $data + ['role' => 'editor', 'is_active' => true], $admin), 'own role');
        $this->expectRejected(fn () => $this->service()->updateStaff($admin, $data + ['role' => 'super_admin', 'is_active' => false], $admin), 'own active');
        $this->expectRejected(fn () => $this->service()->setActive($admin, false, $admin), 'own setActive');
        $this->expectRejected(fn () => $this->service()->delete($admin, $admin), 'own delete');

        // ویرایش نام خودش بدون تغییر نقش و وضعیت مجاز است
        $this->service()->updateStaff($admin, $data + ['role' => 'super_admin', 'is_active' => true], $admin);
        $this->assertSame('self.edit', $admin->fresh()?->username);
        $this->assertTrue($other->fresh()?->hasRole('super_admin'));
    }

    public function test_panel_hides_self_actions_and_disables_role_for_own_row(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $other = $this->makePanelUser('editor');
        $this->actingAs($admin, 'admin');

        Livewire::test(ManageStaffUsers::class)
            ->assertTableActionHidden('toggleActive', $admin)
            ->assertTableActionHidden('delete', $admin)
            ->assertTableActionVisible('toggleActive', $other)
            ->assertTableActionVisible('delete', $other);
    }

    public function test_the_last_active_super_admin_cannot_be_deleted_deactivated_or_demoted(): void
    {
        $last = $this->makePanelUser('super_admin');
        // مدیری که خودش غیرفعال شده (مثلاً در لحظه‌ی هم‌زمانی) نمی‌تواند آخرین مدیر فعال را بردارد
        $inactiveActor = $this->makePanelUser('super_admin', active: false);
        $data = ['name' => $last->name, 'username' => 'last.admin', 'email' => $last->email];

        $this->expectRejected(fn () => $this->service()->delete($last, $inactiveActor), 'delete last');
        $this->expectRejected(fn () => $this->service()->setActive($last, false, $inactiveActor), 'deactivate last');
        $this->expectRejected(fn () => $this->service()->updateStaff($last, $data + ['role' => 'editor', 'is_active' => true], $inactiveActor), 'demote last');
        $this->expectRejected(fn () => $this->service()->updateStaff($last, $data + ['role' => 'super_admin', 'is_active' => false], $inactiveActor), 'deactivate via edit');

        $fresh = $last->fresh();
        $this->assertTrue($fresh?->hasRole('super_admin') && $fresh->is_active);
        $this->assertSame(1, $this->service()->activeSuperAdminCount());
    }

    public function test_a_super_admin_can_be_removed_when_another_active_one_remains(): void
    {
        $actor = $this->makePanelUser('super_admin');
        $second = $this->makePanelUser('super_admin');
        $third = $this->makePanelUser('super_admin');

        $this->service()->setActive($second, false, $actor);
        $this->assertFalse($second->fresh()?->is_active);

        $this->service()->delete($third, $actor);
        $this->assertNull(User::query()->find($third->id));
        $this->assertSame(1, $this->service()->activeSuperAdminCount());
    }

    public function test_inactive_super_admins_do_not_count_as_a_remaining_admin(): void
    {
        $actor = $this->makePanelUser('super_admin', active: false);
        $onlyActive = $this->makePanelUser('super_admin');
        $this->makePanelUser('super_admin', active: false);

        $this->expectRejected(fn () => $this->service()->setActive($onlyActive, false, $actor), 'inactive admins do not count');
    }

    // ---- فعال/غیرفعال و رمز موقت ----

    public function test_deactivated_staff_is_logged_out_of_the_panel(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $editor = $this->makePanelUser('editor');
        $this->service()->setActive($editor, false, $admin);

        $this->actingAs($editor->fresh() ?? $editor, 'admin')->get($this->dashboardUrl())->assertRedirect();
        $this->assertDatabaseHas('activity_log', ['log_name' => 'users', 'event' => 'deactivated']);
    }

    public function test_temporary_password_is_validated_hashed_and_flags_the_user(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $editor = $this->makePanelUser('editor');

        $this->expectRejected(fn () => $this->service()->setTemporaryPassword($editor, 'short-pass', $admin), 'too short');

        $this->service()->setTemporaryPassword($editor, 'A-Good-Temp-Pass-1', $admin);
        $fresh = $editor->fresh();
        $this->assertTrue(Hash::check('A-Good-Temp-Pass-1', (string) $fresh?->password));
        $this->assertTrue($fresh?->must_change_password);

        // رمز خود مدیر «موقت» نیست
        $this->service()->setTemporaryPassword($admin, 'My-Own-New-Pass-1', $admin);
        $this->assertFalse($admin->fresh()?->must_change_password);
    }

    public function test_temporary_password_action_in_the_panel(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $reporter = $this->makePanelUser('reporter');

        Livewire::test(ManageStaffUsers::class)
            ->callAction(TestAction::make('setPassword')->table($reporter), ['password' => 'Panel-Set-Pass-123'])
            ->assertNotified('رمز موقت تعیین شد');

        $this->assertTrue(Hash::check('Panel-Set-Pass-123', (string) $reporter->fresh()?->password));

        Livewire::test(ManageStaffUsers::class)
            ->callAction(TestAction::make('setPassword')->table($reporter), ['password' => 'short'])
            ->assertHasActionErrors(['password']);
    }

    public function test_generated_passwords_are_strong_and_unique(): void
    {
        $passwords = array_map(fn () => UserService::generatePassword(), range(1, 20));

        $this->assertCount(20, array_unique($passwords));
        foreach ($passwords as $password) {
            $this->assertSame(16, strlen($password));
            $this->assertMatchesRegularExpression('/^[A-Za-z2-9]+$/', $password);
        }
        $this->assertSame(24, strlen(UserService::generatePassword(24)));
    }

    // ---- حذف و اعضا ----

    public function test_member_can_be_deactivated_and_deleted_from_the_member_list(): void
    {
        $this->actingAs($this->makePanelUser('super_admin'), 'admin');
        $member = $this->member();

        Livewire::test(ManageMemberUsers::class)
            ->callAction(TestAction::make('toggleActive')->table($member))
            ->assertNotified('کاربر غیرفعال شد');
        $this->assertFalse($member->fresh()?->is_active);

        Livewire::test(ManageMemberUsers::class)->callAction(TestAction::make('delete')->table($member));
        $this->assertNull(User::query()->find($member->id));
    }

    public function test_staff_with_content_cannot_be_deleted_but_can_be_deactivated(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $author = $this->makePanelUser('reporter');
        $this->makeNews($author, NewsStatus::Draft);

        $this->expectRejected(fn () => $this->service()->delete($author, $admin), 'author with news');
        $this->assertNotNull(User::query()->find($author->id));

        $this->service()->setActive($author, false, $admin);
        $this->assertFalse($author->fresh()?->is_active);
    }

    public function test_users_with_any_history_are_never_deleted(): void
    {
        $admin = $this->makePanelUser('super_admin');
        $member = $this->member('history@example.com');
        DB::table('bookmarks')->insert(['user_id' => $member->id, 'news_id' => $this->makeNews($this->makePanelUser('editor'))->id, 'created_at' => now(), 'updated_at' => now()]);

        $this->expectRejected(fn () => $this->service()->delete($member, $admin), 'member with bookmark');
        $this->assertNotNull(User::query()->find($member->id));

        // کاربری که فقط در لاگ فعالیت عامل بوده هم حذف نمی‌شود
        $actorOnly = $this->makePanelUser('editor');
        activity('x')->causedBy($actorOnly)->log('کاری انجام داد');
        $this->expectRejected(fn () => $this->service()->delete($actorOnly, $admin), 'activity causer');
    }
}
