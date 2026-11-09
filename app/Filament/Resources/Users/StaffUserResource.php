<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ManageStaffUsers;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Users\UserService;
use App\Support\PersianFormat;
use App\Support\RoleLabels;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * کارکنان پنل (فقط مدیر کل؛ UserPolicy). همه‌ی قواعد (ویرایش خود، آخرین مدیر کل، رمز موقت) در UserService اجبار می‌شود.
 */
class StaffUserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'staff-users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'کارکنان';

    protected static ?string $modelLabel = 'کاربر پنل';

    protected static ?string $pluralModelLabel = 'کارکنان';

    /** فقط کاربرانی که یکی از نقش‌های پنل را دارند */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('roles:id,name')->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', array_keys(RoleLabels::staffOptions())));
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->label('نام')->required()->maxLength(255),
            TextInput::make('username')
                ->label('نام کاربری')
                ->helperText('حروف انگلیسی، عدد، نقطه و زیرخط (۳ تا ۳۰ نویسه)')
                ->required()
                ->maxLength(30)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('email')->label('ایمیل')->email()->required()->maxLength(255)->extraInputAttributes(['dir' => 'ltr']),
            Select::make('role')
                ->label('نقش')
                ->options(RoleLabels::staffOptions())
                ->required()
                ->native(false)
                ->disabled(fn (?User $record): bool => self::isSelf($record))
                ->helperText(fn (?User $record): ?string => self::isSelf($record) ? 'نقش حساب خودتان را نمی‌توانید تغییر دهید.' : null),
            Toggle::make('is_active')
                ->label('فعال')
                ->default(true)
                ->disabled(fn (?User $record): bool => self::isSelf($record)),
            self::passwordField()->required(fn (?User $record): bool => $record === null)->visible(fn (?User $record): bool => $record === null),
        ]);
    }

    /** فیلد رمز موقت با دکمه تولید رمز؛ رمز بعد از ذخیره دیگر نمایش داده نمی‌شود */
    public static function passwordField(): TextInput
    {
        return TextInput::make('password')
            ->label('رمز موقت')
            ->helperText('حداقل '.UserService::MIN_PASSWORD_LENGTH.' نویسه. کاربر در اولین ورود باید رمز خودش را بگذارد؛ این رمز را به‌صورت امن به او بدهید.')
            ->password()
            ->revealable()
            ->autocomplete('new-password')
            ->minLength(UserService::MIN_PASSWORD_LENGTH)
            ->maxLength(200)
            ->extraInputAttributes(['dir' => 'ltr'])
            ->hintAction(
                Action::make('generatePassword')
                    ->label('تولید رمز تصادفی')
                    ->action(fn (Set $set) => $set('password', UserService::generatePassword())),
            );
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('username')->label('نام کاربری')->placeholder('—')->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('email')->label('ایمیل')->searchable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('role')
                    ->label('نقش')
                    ->badge()
                    ->state(fn (User $record): string => RoleLabels::label((string) $record->roles->pluck('name')->first())),
                TextColumn::make('is_active')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (User $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
                TextColumn::make('must_change_password')
                    ->label('رمز موقت')
                    ->state(fn (User $record): string => $record->must_change_password ? 'باید عوض کند' : '—'),
                TextColumn::make('created_at')->label('ساخته شد')->state(fn (User $record): string => PersianFormat::date($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('role')
                    ->label('نقش')
                    ->options(RoleLabels::staffOptions())
                    ->query(fn (Builder $query, array $data): Builder => isset($data['value']) && $data['value'] !== '' ? $query->whereHas('roles', fn (Builder $roles) => $roles->where('name', $data['value'])) : $query),
                SelectFilter::make('is_active')->label('وضعیت')->options(['1' => 'فعال', '0' => 'غیرفعال']),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('ویرایش کاربر پنل')
                    ->mutateRecordDataUsing(function (array $data, User $record): array {
                        $data['role'] = $record->roles->pluck('name')->first();

                        return $data;
                    })
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            abort_unless($record instanceof User, 404);

                            // فیلدهای غیرفعال‌شده در فرم (کاربر خودش) در داده نمی‌آیند؛ مقدار فعلی نگه داشته می‌شود
                            $data['role'] ??= $record->roles->pluck('name')->first();
                            $data['is_active'] ??= $record->is_active;

                            return app(UserService::class)->updateStaff($record, $data, self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                self::passwordAction(),
                self::revokeSessionsAction(),
                self::unlockLoginAction(),
                self::toggleActiveAction(),
                self::deleteAction(),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('کاربر پنل جدید')
                    ->modalHeading('کاربر پنل جدید')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            return app(UserService::class)->createStaff($data, self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ساخته نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new User;
                        }
                    }),
            ])
            ->emptyStateHeading('کاربری پیدا نشد');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageStaffUsers::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof User ? $record->name : 'کاربر';
    }

    /** تعیین رمز موقت تازه */
    public static function passwordAction(): Action
    {
        return Action::make('setPassword')
            ->label('رمز موقت')
            ->icon(Heroicon::OutlinedKey)
            ->color('gray')
            ->modalHeading(fn (User $record): string => 'رمز موقت برای '.$record->name)
            ->modalSubmitActionLabel('ذخیره رمز')
            ->schema([self::passwordField()->required()])
            ->action(function (User $record, array $data, Action $action): void {
                try {
                    app(UserService::class)->setTemporaryPassword($record, (string) $data['password'], self::actor());

                    Notification::make()->success()->title('رمز موقت تعیین شد')->body($record->is(self::actor()) ? null : 'کاربر در اولین ورود باید رمز خودش را بگذارد.')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /** بستن همه‌ی نشست‌های باز کاربر (مثلاً گم شدن دستگاه) */
    public static function revokeSessionsAction(): Action
    {
        return Action::make('revokeSessions')
            ->label('باطل کردن نشست‌ها')
            ->icon(Heroicon::OutlinedArrowRightStartOnRectangle)
            ->color('warning')
            ->requiresConfirmation()
            ->modalDescription('همه‌ی نشست‌های باز این کاربر در پنل بسته می‌شود و باید دوباره وارد شود.')
            ->action(function (User $record, Action $action): void {
                try {
                    app(UserService::class)->revokeSessions($record, self::actor());
                    Notification::make()->success()->title('نشست‌های کاربر باطل شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    /** برداشتن قفل موقت ورود (بعد از تلاش‌های ناموفق)؛ فقط وقتی قفل است دیده می‌شود */
    public static function unlockLoginAction(): Action
    {
        return Action::make('unlockLogin')
            ->label('برداشتن قفل ورود')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('success')
            ->visible(fn (User $record): bool => app(UserService::class)->isLoginLocked($record))
            ->requiresConfirmation()
            ->action(function (User $record, Action $action): void {
                try {
                    app(UserService::class)->unlockLogin($record, self::actor());
                    Notification::make()->success()->title('قفل ورود برداشته شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    public static function toggleActiveAction(): Action
    {
        return Action::make('toggleActive')
            ->label(fn (User $record): string => $record->is_active ? 'قفل حساب (غیرفعال کردن)' : 'باز کردن حساب (فعال کردن)')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('warning')
            ->requiresConfirmation()
            ->visible(fn (User $record): bool => ! self::isSelf($record))
            ->action(function (User $record, Action $action): void {
                try {
                    app(UserService::class)->setActive($record, ! $record->is_active, self::actor());

                    Notification::make()->success()->title($record->is_active ? 'کاربر فعال شد' : 'کاربر غیرفعال شد')->send();
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('انجام نشد')->body($exception->getMessage())->send();
                    $action->halt();
                }
            });
    }

    public static function deleteAction(): DeleteAction
    {
        return DeleteAction::make()
            ->modalDescription('کاربری که محتوا یا سابقه دارد حذف نمی‌شود؛ به‌جای آن غیرفعالش کنید.')
            ->visible(fn (User $record): bool => ! self::isSelf($record))
            ->using(function (Model $record, DeleteAction $action): bool {
                try {
                    abort_unless($record instanceof User, 404);

                    app(UserService::class)->delete($record, self::actor());
                } catch (AdminActionException $exception) {
                    $action->failureNotificationTitle($exception->getMessage());

                    return false;
                }

                return true;
            });
    }

    public static function isSelf(?Model $record): bool
    {
        $user = Filament::auth()->user();

        return $record instanceof User && $record->exists && $user instanceof User && $record->is($user);
    }

    public static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
