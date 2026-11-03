<?php

namespace App\Filament\Resources\Users;

use App\Filament\Resources\Users\Pages\ManageMemberUsers;
use App\Models\User;
use App\Support\PersianFormat;
use App\Support\RoleLabels;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * اعضای سایت (کاربران بدون نقش پنل؛ فقط مدیر کل). فقط مشاهده، فعال/غیرفعال، رمز موقت و حذف؛ ساخت کاربر
 * از ثبت‌نام عمومی سایت است. قواعد در UserService اجبار می‌شود.
 */
class MemberUserResource extends Resource
{
    protected static ?string $model = User::class;

    protected static ?string $slug = 'member-users';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUsers;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'اعضای سایت';

    protected static ?string $modelLabel = 'عضو سایت';

    protected static ?string $pluralModelLabel = 'اعضای سایت';

    public static function canCreate(): bool
    {
        return false;
    }

    /** کاربرانی که هیچ‌یک از نقش‌های پنل را ندارند */
    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->whereDoesntHave('roles', fn (Builder $roles) => $roles->whereIn('name', array_keys(RoleLabels::staffOptions())));
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('name')->label('نام')->searchable(),
                TextColumn::make('username')->label('نام کاربری')->placeholder('—')->searchable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('email')->label('ایمیل')->searchable()->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('is_active')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (User $record): string => $record->is_active ? 'فعال' : 'غیرفعال')
                    ->color(fn (string $state): string => $state === 'فعال' ? 'success' : 'gray'),
                TextColumn::make('created_at')->label('عضویت')->state(fn (User $record): string => PersianFormat::date($record->created_at)),
            ])
            ->filters([
                SelectFilter::make('is_active')->label('وضعیت')->options(['1' => 'فعال', '0' => 'غیرفعال']),
            ])
            ->recordActions([
                StaffUserResource::passwordAction(),
                StaffUserResource::toggleActiveAction(),
                StaffUserResource::deleteAction(),
            ])
            ->emptyStateHeading('هنوز عضوی ثبت‌نام نکرده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageMemberUsers::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof User ? $record->name : 'عضو';
    }
}
