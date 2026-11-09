<?php

namespace App\Services\Users;

use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Auth\AdminSessions;
use App\Services\Auth\LoginLockout;
use App\Support\RoleLabels;
use App\Support\Security\StaffPasswordPolicy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/**
 * مدیریت کاربران پنل و اعضای سایت (فقط مدیر کل).
 *
 * قواعد امنیتی اینجا اجبار می‌شود، نه در فرم (فرم قابل دست‌کاری است):
 * - مدیر کل نقش و فعال‌بودن خودش را عوض نمی‌کند و خودش را حذف نمی‌کند.
 * - آخرین مدیر کل فعال هرگز حذف، غیرفعال یا تنزل داده نمی‌شود، حتی توسط خودش یا مدیر دیگر که همزمان تنزل می‌یابد.
 * - رمزی که مدیر تعیین می‌کند «موقت» است (must_change_password) و کاربر در اولین ورود باید رمز خودش را بگذارد.
 */
class UserService
{
    /** نام لاگ فعالیت */
    public const LOG_NAME = 'users';

    /** جدول => ستونی که به کاربر اشاره می‌کند؛ هر ردیف یعنی «سابقه» و مانع حذف */
    private const HISTORY_COLUMNS = [
        'news' => 'author_id',
        'media' => 'uploaded_by',
        'revisions' => 'user_id',
        'comments' => 'user_id',
        'poll_votes' => 'user_id',
        'bookmarks' => 'user_id',
        'newsletter_subscribers' => 'user_id',
        'contact_messages' => 'replied_by',
        'news_imports' => 'user_id',
        'passkeys' => 'user_id',
    ];

    /** کمترین طول رمز (نویسه) */
    public const MIN_PASSWORD_LENGTH = 12;

    /**
     * ساخت کاربر پنل.
     *
     * @param  array<string, mixed>  $data  name، username، email، role، password، is_active
     *
     * @throws AdminActionException
     */
    public function createStaff(array $data, User $actor): User
    {
        $this->authorize($actor, 'create');
        $role = $this->staffRole((string) ($data['role'] ?? ''));
        $clean = $this->validated($data, null);

        $user = DB::transaction(function () use ($clean, $role, $data): User {
            $user = new User;
            $user->fill([
                'name' => $clean['name'],
                'username' => $clean['username'],
                'email' => $clean['email'],
                'password' => (string) ($data['password'] ?? ''),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
            // ایمیل واقعی در دسترس نیست؛ تأیید ایمیل برای کاربر پنل معنا ندارد
            $user->forceFill(['email_verified_at' => now(), 'must_change_password' => true])->save();
            $user->syncRoles([$role]);

            return $user;
        });

        $this->log($user, $actor, 'created', 'ساخت کاربر پنل', ['role' => $role]);

        return $user;
    }

    /**
     * ویرایش کاربر پنل (نام، نام کاربری، ایمیل، نقش، فعال بودن).
     *
     * @param  array<string, mixed>  $data  name، username، email، role، is_active
     *
     * @throws AdminActionException
     */
    public function updateStaff(User $user, array $data, User $actor): User
    {
        $this->authorize($actor, 'update', $user);
        $newRole = $this->staffRole((string) ($data['role'] ?? ''));
        $newActive = (bool) ($data['is_active'] ?? $user->is_active);
        $oldRole = $this->currentRole($user);

        $roleChanged = $oldRole !== $newRole;
        $activeChanged = $user->is_active !== $newActive;

        if ($user->is($actor) && ($roleChanged || $activeChanged)) {
            throw new AdminActionException('نمی‌توانید نقش یا فعال بودن حساب خودتان را تغییر دهید.');
        }

        if ($user->hasRole(RoleLabels::SUPER_ADMIN) && ($newRole !== RoleLabels::SUPER_ADMIN || ! $newActive)) {
            $this->assertNotLastSuperAdmin($user, 'تنزل یا غیرفعال');
        }

        $clean = $this->validated($data, (int) $user->getKey());

        DB::transaction(function () use ($user, $clean, $newRole, $newActive, $roleChanged): void {
            $user->fill(['name' => $clean['name'], 'username' => $clean['username'], 'email' => $clean['email'], 'is_active' => $newActive])->save();

            if ($roleChanged) {
                $user->syncRoles([$newRole]);
            }
        });

        $this->log($user, $actor, 'updated', 'ویرایش کاربر پنل', array_filter([
            'role_changed' => $roleChanged ? ['from' => $oldRole, 'to' => $newRole] : null,
            'active_changed' => $activeChanged ? $newActive : null,
        ], fn ($value): bool => $value !== null));

        return $user;
    }

    /**
     * فعال یا غیرفعال کردن (کارکنان و اعضا).
     *
     * @throws AdminActionException
     */
    public function setActive(User $user, bool $active, User $actor): User
    {
        $this->authorize($actor, 'update', $user);

        if ($user->is($actor)) {
            throw new AdminActionException('نمی‌توانید فعال بودن حساب خودتان را تغییر دهید.');
        }

        if (! $active && $user->hasRole(RoleLabels::SUPER_ADMIN)) {
            $this->assertNotLastSuperAdmin($user, 'غیرفعال');
        }

        if ($user->is_active !== $active) {
            $user->is_active = $active;
            $user->save();
            if (! $active) {
                // قفل حساب: نشست‌های باز همین حالا بسته می‌شوند، نه در ورود بعدی
                app(AdminSessions::class)->revoke($user);
            }
            $this->log($user, $actor, $active ? 'activated' : 'deactivated', $active ? 'فعال‌سازی کاربر' : 'غیرفعال‌سازی کاربر');
        }

        return $user;
    }

    /**
     * بستن همه‌ی نشست‌های پنل یک کاربر (مثلاً گم شدن لپ‌تاپ یا خروج کارمند)؛ کاربر باید دوباره وارد شود.
     *
     * @throws AdminActionException
     */
    public function revokeSessions(User $user, User $actor): void
    {
        $this->authorize($actor, 'update', $user);
        app(AdminSessions::class)->revoke($user, keepCurrent: $user->is($actor));
        $this->log($user, $actor, 'sessions_revoked', 'باطل کردن نشست‌های کاربر');
    }

    /**
     * برداشتن قفل موقت ورود (بعد از تلاش‌های ناموفق) برای ایمیل و نام کاربری این کاربر.
     *
     * @throws AdminActionException
     */
    public function unlockLogin(User $user, User $actor): void
    {
        $this->authorize($actor, 'update', $user);
        $lockout = app(LoginLockout::class);
        foreach (array_filter([$user->email, $user->username]) as $login) {
            $lockout->unlockAccount((string) $login);
        }
        $this->log($user, $actor, 'login_unlocked', 'برداشتن قفل ورود کاربر');
    }

    /** آیا ورود این کاربر الان به‌خاطر تلاش‌های ناموفق قفل است؟ */
    public function isLoginLocked(User $user): bool
    {
        $lockout = app(LoginLockout::class);

        return collect([$user->email, $user->username])->filter()->contains(fn (string $login): bool => $lockout->isAccountLocked($login));
    }

    /**
     * تعیین رمز موقت. رمز در هیچ لاگی ثبت نمی‌شود؛ کاربر در اولین ورود باید آن را عوض کند.
     * برای حساب خود مدیر «موقت» نیست (او همین الان رمز را می‌داند).
     *
     * @throws AdminActionException
     */
    public function setTemporaryPassword(User $user, string $password, User $actor): User
    {
        $this->authorize($actor, 'update', $user);
        $this->assertPasswordRules($password);

        $user->password = $password;
        $user->forceFill(['must_change_password' => ! $user->is($actor)])->save();
        // رمز تازه یعنی هیچ نشست قدیمی این کاربر نباید باز بماند (برای خود مدیر، نشست همین مرورگر می‌ماند)
        app(AdminSessions::class)->revoke($user, keepCurrent: $user->is($actor));

        $this->log($user, $actor, 'password_set', 'تعیین رمز موقت برای کاربر');

        return $user;
    }

    /**
     * حذف کاربر. کاربری که محتوا دارد (کلید خارجی) حذف نمی‌شود و باید غیرفعال شود؛ چیزی خراب یا بی‌صاحب نمی‌شود.
     *
     * @throws AdminActionException
     */
    public function delete(User $user, User $actor): void
    {
        $this->authorize($actor, 'delete', $user);

        if ($user->is($actor)) {
            throw new AdminActionException('نمی‌توانید حساب خودتان را حذف کنید.');
        }

        if ($user->hasRole(RoleLabels::SUPER_ADMIN)) {
            $this->assertNotLastSuperAdmin($user, 'حذف');
        }

        $this->assertHasNoHistory($user);

        $snapshot = ['name' => $user->name, 'role' => $this->currentRole($user)];

        try {
            DB::transaction(fn () => $user->delete());
        } catch (QueryException) {
            throw new AdminActionException('این کاربر محتوا یا سابقه دارد و حذف نمی‌شود؛ به‌جای آن غیرفعالش کنید.');
        }

        activity(self::LOG_NAME)
            ->causedBy($actor)
            ->event('deleted')
            ->withProperties($snapshot)
            ->log('حذف کاربر');
    }

    /** رمز تصادفی قوی برای دکمه «تولید رمز» (حروف و عدد بدون نویسه‌های مبهم) */
    public static function generatePassword(int $length = 16): string
    {
        $alphabet = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $password;
    }

    /**
     * تعداد مدیران کل فعال.
     */
    public function activeSuperAdminCount(): int
    {
        return User::query()->role(RoleLabels::SUPER_ADMIN)->where('is_active', true)->count();
    }

    /** @throws AdminActionException */
    public function assertPasswordRules(string $password): void
    {
        $validator = Validator::make(['password' => $password], ['password' => ['required', 'string', ...StaffPasswordPolicy::rules(), 'max:200']]);

        if ($validator->fails()) {
            throw new AdminActionException(StaffPasswordPolicy::MESSAGE);
        }
    }

    /**
     * آخرین مدیر کل فعال بودنِ این کاربر را می‌سنجد.
     * چرا شمارش با قفل: دو درخواست هم‌زمان نباید هر دو «یکی دیگر هست» ببینند و هر دو مدیر را غیرفعال کنند.
     *
     * @throws AdminActionException
     */
    private function assertNotLastSuperAdmin(User $user, string $action): void
    {
        $others = DB::transaction(function () use ($user): int {
            User::query()->role(RoleLabels::SUPER_ADMIN)->lockForUpdate()->pluck('id');

            return User::query()->role(RoleLabels::SUPER_ADMIN)->where('is_active', true)->whereKeyNot($user->getKey())->count();
        });

        if ($others < 1) {
            throw new AdminActionException("این آخرین مدیر کل فعال است و {$action} آن ممکن نیست؛ ابتدا مدیر کل دیگری بسازید.");
        }
    }

    /**
     * کاربری که هر سابقه‌ای دارد حذف نمی‌شود.
     * چرا بررسی صریح: کلید خارجی‌های بیشتر جدول‌ها nullOnDelete یا cascade هستند؛ حذف کاربر بی‌صدا نویسنده‌ی خبرها را خالی
     * و رأی‌ها، نشان‌کردن‌ها و کلیدهای ورود او را پاک می‌کرد. قانون حفظ داده: به‌جای حذف، غیرفعال می‌شود.
     *
     * @throws AdminActionException
     */
    private function assertHasNoHistory(User $user): void
    {
        foreach (self::HISTORY_COLUMNS as $table => $column) {
            if (DB::table($table)->where($column, $user->getKey())->exists()) {
                throw new AdminActionException('این کاربر محتوا یا سابقه دارد و حذف نمی‌شود؛ به‌جای آن غیرفعالش کنید.');
            }
        }

        if (DB::table('activity_log')->where('causer_type', $user->getMorphClass())->where('causer_id', $user->getKey())->exists()) {
            throw new AdminActionException('این کاربر در لاگ فعالیت سابقه دارد و حذف نمی‌شود؛ به‌جای آن غیرفعالش کنید.');
        }
    }

    /** @throws AdminActionException */
    private function authorize(User $actor, string $ability, ?User $target = null): void
    {
        $allowed = $target === null
            ? Gate::forUser($actor)->allows($ability, User::class)
            : Gate::forUser($actor)->allows($ability, $target);

        if (! $allowed) {
            throw new AdminActionException('فقط مدیر کل می‌تواند کاربران را مدیریت کند.');
        }
    }

    /** @throws AdminActionException */
    private function staffRole(string $role): string
    {
        if (! array_key_exists($role, RoleLabels::staffOptions())) {
            throw new AdminActionException('نقش انتخاب‌شده معتبر نیست.');
        }

        return $role;
    }

    private function currentRole(User $user): ?string
    {
        $name = $user->roles()->value('name');

        return is_string($name) ? $name : null;
    }

    /**
     * اعتبارسنجی نام، نام کاربری و ایمیل؛ نام کاربری با حروف کوچک یکسان می‌شود.
     *
     * @param  array<string, mixed>  $data
     * @return array{name: string, username: string, email: string}
     *
     * @throws AdminActionException
     */
    private function validated(array $data, ?int $ignoreId): array
    {
        $input = [
            'name' => trim((string) ($data['name'] ?? '')),
            'username' => User::normalizeUsername((string) ($data['username'] ?? '')),
            'email' => mb_strtolower(trim((string) ($data['email'] ?? ''))),
        ];

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'username' => User::usernameRules($ignoreId),
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class, 'email')->ignore($ignoreId)],
        ]);

        if ($validator->fails()) {
            throw new AdminActionException((string) $validator->errors()->first());
        }

        if (! array_key_exists('password', $data) || $ignoreId !== null) {
            return $input;
        }

        $this->assertPasswordRules((string) $data['password']);

        return $input;
    }

    /** @param  array<string, mixed>  $properties */
    private function log(User $user, User $actor, string $event, string $description, array $properties = []): void
    {
        activity(self::LOG_NAME)
            ->performedOn($user)
            ->causedBy($actor)
            ->event($event)
            ->withProperties($properties)
            ->log($description);
    }
}
