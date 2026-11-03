<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Users\RolePermissionService;
use App\Support\RoleLabels;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Spatie\Permission\Models\Role;
use UnitEnum;

/**
 * نقش‌ها و دسترسی‌ها (فقط مدیر کل): مشاهده و ویرایش دسترسی هر نقش با چک‌باکس.
 * نقش super_admin فقط نمایش داده می‌شود و ویرایش نمی‌شود. منطق در RolePermissionService اجبار می‌شود.
 */
class RolePermissions extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'نقش‌ها و دسترسی‌ها';

    protected static ?string $title = 'نقش‌ها و دسترسی‌ها';

    protected static ?string $slug = 'roles';

    protected string $view = 'filament.admin.pages.role-permissions';

    /** نقش انتخاب‌شده (super_admin هم برای مشاهده انتخاب‌پذیر است) */
    public string $role = '';

    /** @var array<int, mixed> دسترسی‌های تیک‌خورده‌ی نقش انتخاب‌شده (از مرورگر می‌آید؛ در سرویس اعتبارسنجی می‌شود) */
    public array $selected = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('viewAny', Role::class);
    }

    public function mount(): void
    {
        $this->role = (string) array_key_first($this->service()->editableRoles());
        $this->loadSelected();
    }

    public function updatedRole(): void
    {
        $this->loadSelected();
    }

    /** @return array<string, string> */
    public function roleOptions(): array
    {
        return [...$this->service()->editableRoles(), RoleLabels::SUPER_ADMIN => RoleLabels::label(RoleLabels::SUPER_ADMIN).' (قابل ویرایش نیست)'];
    }

    /** @return array<string, array<string, string>> */
    public function catalog(): array
    {
        return $this->service()->catalog();
    }

    public function isReadOnly(): bool
    {
        return $this->role === RoleLabels::SUPER_ADMIN;
    }

    public function save(): void
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User && self::canAccess(), 403);

        try {
            $result = $this->service()->sync($this->role, array_values(array_map('strval', $this->selected)), $user);

            Notification::make()->success()->title('دسترسی‌های نقش ذخیره شد')
                ->body($result['added'] === [] && $result['removed'] === [] ? 'تغییری نبود.' : count($result['added']).' دسترسی اضافه و '.count($result['removed']).' دسترسی برداشته شد.')
                ->send();
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
        }

        $this->loadSelected();
    }

    private function loadSelected(): void
    {
        $this->selected = $this->isReadOnly()
            ? array_merge(...array_map('array_keys', array_values($this->catalog())))
            : $this->service()->permissionsOf($this->role);
    }

    private function service(): RolePermissionService
    {
        return app(RolePermissionService::class);
    }
}
