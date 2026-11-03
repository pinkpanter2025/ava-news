<?php

namespace App\Filament\Resources\Redirects;

use App\Filament\Resources\Redirects\Pages\ManageRedirects;
use App\Models\Redirect;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Redirects\RedirectService;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * ریدایرکت‌ها (دبیر به بالا؛ RedirectPolicy). همه‌ی قواعد (مسیر، مقصد، حلقه) در RedirectService اجبار می‌شود،
 * نه فقط در فرم، تا «ساخت ریدایرکت» از لیست ۴۰۴ و تغییر نامک خبر هم همین قواعد را داشته باشند.
 */
class RedirectResource extends Resource
{
    protected static ?string $model = Redirect::class;

    protected static ?string $slug = 'redirects';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnRight;

    protected static string|UnitEnum|null $navigationGroup = 'ابزارها';

    protected static ?int $navigationSort = 9;

    protected static ?string $navigationLabel = 'ریدایرکت‌ها';

    protected static ?string $modelLabel = 'ریدایرکت';

    protected static ?string $pluralModelLabel = 'ریدایرکت‌ها';

    public static function form(Schema $schema): Schema
    {
        return $schema->components(self::formFields());
    }

    /**
     * فیلدهای مشترک فرم (ریدایرکت دستی و «ساخت ریدایرکت» از لیست ۴۰۴).
     *
     * @return list<Select|TextInput>
     */
    public static function formFields(): array
    {
        return [
            TextInput::make('from_path')
                ->label('مسیر قدیمی')
                ->helperText('فقط مسیر، مثل /news/12/نامک-قدیمی (بدون دامنه و بدون ?query).')
                ->required()
                ->maxLength(500)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('to_path')
                ->label('مسیر جدید')
                ->helperText('مسیر داخلی (مثل /news/12/نامک-جدید) یا آدرس کامل http/https.')
                ->required()
                ->maxLength(RedirectService::MAX_TARGET_LENGTH)
                ->extraInputAttributes(['dir' => 'ltr']),
            Select::make('status_code')
                ->label('نوع ریدایرکت')
                ->options([301 => '۳۰۱ — دائمی (برای سئو، پیش‌فرض)', 302 => '۳۰۲ — موقت'])
                ->default(301)
                ->required()
                ->native(false),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->columns([
                TextColumn::make('from_path')->label('مسیر قدیمی')->searchable()->limit(60)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('to_path')->label('مسیر جدید')->searchable()->limit(60)->extraAttributes(['dir' => 'ltr']),
                TextColumn::make('status_code')->label('کد')->badge()->state(fn (Redirect $record): string => PersianFormat::number((int) $record->status_code)),
                TextColumn::make('hits')->label('تعداد استفاده')->sortable()->state(fn (Redirect $record): string => PersianFormat::number((int) $record->hits)),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('ویرایش ریدایرکت')
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            abort_unless($record instanceof Redirect, 404);

                            return app(RedirectService::class)->update($record, (string) $data['from_path'], (string) $data['to_path'], (int) $data['status_code'], self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                DeleteAction::make()->modalDescription('فقط ریدایرکت حذف می‌شود؛ آدرس قدیمی دوباره ۴۰۴ می‌دهد.'),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('ریدایرکت جدید')
                    ->modalHeading('ریدایرکت جدید')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            return app(RedirectService::class)->create((string) $data['from_path'], (string) $data['to_path'], (int) $data['status_code'], self::actor());
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new Redirect;
                        }
                    }),
            ])
            ->emptyStateHeading('هنوز ریدایرکتی ثبت نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageRedirects::route('/'),
        ];
    }

    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Redirect ? $record->from_path : 'ریدایرکت';
    }

    public static function actor(): User
    {
        $user = Filament::auth()->user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
