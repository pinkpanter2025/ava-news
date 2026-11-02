<?php

namespace App\Filament\Resources\Menus\RelationManagers;

use App\Enums\SpecialMenuLink;
use App\Models\Category;
use App\Models\Menu;
use App\Models\MenuItem;
use App\Models\Page;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Menus\MenuItemService;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * آیتم‌های یک منو: دو سطح، لینک به دسته/صفحه/آدرس سفارشی/آدرس ویژه، فعال/غیرفعال و ترتیب.
 *
 * ترتیب: دکمه‌های «بالا/پایین» فقط درون هم‌والدها (MenuItemService → SiblingOrder). reorder سراسری Filament عمداً خاموش است
 * چون آرایه‌ی شناسه از مرورگر می‌آید و فهرست درختی را به‌هم می‌ریزد.
 * همه قواعد در MenuItemService اجبار می‌شود؛ فرم فقط راهنمای کاربر است.
 */
class ItemsRelationManager extends RelationManager
{
    protected static string $relationship = 'items';

    protected static ?string $title = 'آیتم‌های منو';

    protected static ?string $modelLabel = 'آیتم';

    protected static ?string $pluralModelLabel = 'آیتم‌ها';

    private const LINK_LABELS = [
        MenuItemService::LINK_CATEGORY => 'دسته',
        MenuItemService::LINK_PAGE => 'صفحه ثابت',
        MenuItemService::LINK_CUSTOM => 'آدرس سفارشی',
        MenuItemService::LINK_SPECIAL => 'آدرس ویژه (خانه، آرشیو، ...)',
    ];

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title.fa')
                ->label('عنوان (فارسی)')
                ->required()
                ->maxLength(100),
            TextInput::make('title.en')
                ->label('عنوان (انگلیسی)')
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr']),
            Select::make('link_type')
                ->label('نوع لینک')
                ->options(self::LINK_LABELS)
                ->default(MenuItemService::LINK_CATEGORY)
                ->required()
                ->native(false)
                ->live(),
            Select::make('category_id')
                ->label('دسته')
                ->options(fn (): array => self::categoryOptions())
                ->searchable()
                ->native(false)
                ->visible(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_CATEGORY)
                ->required(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_CATEGORY),
            Select::make('page_id')
                ->label('صفحه ثابت')
                ->options(fn (): array => self::pageOptions())
                ->searchable()
                ->native(false)
                ->visible(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_PAGE)
                ->required(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_PAGE),
            TextInput::make('url')
                ->label('آدرس')
                ->helperText('مسیر داخلی مثل /about یا آدرس کامل https://example.com ؛ javascript: و مانند آن پذیرفته نمی‌شود.')
                ->maxLength(2048)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->visible(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_CUSTOM)
                ->required(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_CUSTOM)
                ->rules([
                    fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        try {
                            MenuItemService::validatedUrl((string) $value);
                        } catch (AdminActionException $exception) {
                            $fail($exception->getMessage());
                        }
                    },
                ]),
            Select::make('special')
                ->label('آدرس ویژه')
                ->options(SpecialMenuLink::options())
                ->native(false)
                ->visible(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_SPECIAL)
                ->required(fn (Get $get): bool => $get('link_type') === MenuItemService::LINK_SPECIAL),
            Select::make('parent_id')
                ->label('آیتم والد')
                ->placeholder('بدون والد (سطح اول)')
                ->options(fn (?MenuItem $record): array => app(MenuItemService::class)->parentOptions($this->menu(), $record))
                ->native(false)
                ->helperText('حداکثر دو سطح: فقط آیتم سطح اول می‌تواند والد باشد.')
                // آیتمی که زیرآیتم دارد، زیرآیتم دیگری نمی‌شود (عمق دو سطح)
                ->disabled(fn (?MenuItem $record): bool => $record?->exists === true && $record->children()->exists()),
            Toggle::make('is_active')
                ->label('فعال')
                ->default(true),
        ]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                // والد و مقصد (دسته/صفحه) یک‌جا خوانده می‌شوند (بدون N+1)
                ->with(['parent:id,title', 'linkable']))
            // ترتیب درختی: گروه والد، بعد خود والد، بعد فرزندانش به ترتیب sort_order
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('COALESCE((select p.sort_order from menu_items p where p.id = menu_items.parent_id), menu_items.sort_order)')
                ->orderByRaw('COALESCE(menu_items.parent_id, menu_items.id)')
                ->orderByRaw('menu_items.parent_id IS NOT NULL')
                ->orderBy('menu_items.sort_order')
                ->orderBy('menu_items.id'))
            ->paginated(false)
            ->columns([
                TextColumn::make('title')
                    ->label('عنوان')
                    ->state(fn (MenuItem $record): string => ($record->parent_id !== null ? '└ ' : '').$record->getTranslation('title', 'fa'))
                    ->description(fn (MenuItem $record): ?string => $record->getTranslation('title', 'en', false) ?: null),
                TextColumn::make('link_type')
                    ->label('نوع لینک')
                    ->badge()
                    ->state(fn (MenuItem $record): string => self::LINK_LABELS[app(MenuItemService::class)->linkTypeOf($record)]),
                TextColumn::make('destination')
                    ->label('مقصد')
                    ->state(fn (MenuItem $record): string => self::destinationLabel($record))
                    ->limit(50),
                TextColumn::make('parent')
                    ->label('والد')
                    ->state(fn (MenuItem $record): ?string => $record->parent?->getTranslation('title', 'fa'))
                    ->placeholder('—'),
                IconColumn::make('is_active')
                    ->label('فعال')
                    ->boolean(),
            ])
            ->headerActions([
                CreateAction::make()
                    ->label('آیتم جدید')
                    ->modalHeading('آیتم جدید')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            return app(MenuItemService::class)->create($this->menu(), $data);
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new MenuItem;
                        }
                    }),
            ])
            ->recordActions([
                self::moveAction('up'),
                self::moveAction('down'),
                self::toggleActiveAction(),
                EditAction::make()
                    ->modalHeading('ویرایش آیتم')
                    ->mutateRecordDataUsing(function (array $data, MenuItem $record): array {
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان و نوع لینک را لازم دارد
                        $data['title'] = $record->getTranslations('title');
                        $data['link_type'] = app(MenuItemService::class)->linkTypeOf($record);
                        $data['category_id'] = $record->linkable_type === Category::class ? $record->linkable_id : null;
                        $data['page_id'] = $record->linkable_type === Page::class ? $record->linkable_id : null;
                        $data['special'] = $data['link_type'] === MenuItemService::LINK_SPECIAL ? $record->url : null;

                        return $data;
                    })
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            abort_unless($record instanceof MenuItem, 404);

                            return app(MenuItemService::class)->update($record, $data);
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                DeleteAction::make()
                    ->modalDescription('آیتم دارای زیرآیتم حذف نمی‌شود.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            abort_unless($record instanceof MenuItem, 404);

                            app(MenuItemService::class)->delete($record);
                        } catch (AdminActionException $exception) {
                            // پیام روشن دلیل (دارای زیرآیتم) به‌جای پیام کلی «حذف نشد»
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
            ])
            ->emptyStateHeading('هنوز آیتمی اضافه نشده');
    }

    /**
     * جابه‌جایی یک جا بالا/پایین در میان هم‌والدها (همین منو و همین والد).
     * فقط کلید رکورد و جهت از کاربر می‌آید؛ ترتیب جدید را سرور محاسبه می‌کند.
     */
    private static function moveAction(string $direction): Action
    {
        $isUp = $direction === 'up';

        return Action::make('move'.ucfirst($direction))
            ->label($isUp ? 'بالا' : 'پایین')
            ->icon($isUp ? Heroicon::OutlinedArrowUp : Heroicon::OutlinedArrowDown)
            ->iconButton()
            ->color('gray')
            ->tooltip($isUp ? 'یک جا بالاتر (در میان هم‌والدها)' : 'یک جا پایین‌تر (در میان هم‌والدها)')
            ->visible(fn (): bool => self::canManage())
            ->action(function (MenuItem $record) use ($direction): void {
                abort_unless(self::canManage(), 403);

                if (! app(MenuItemService::class)->move($record, $direction)) {
                    Notification::make()->warning()->title($direction === 'up' ? 'این آیتم از قبل اول گروه خود است' : 'این آیتم از قبل آخر گروه خود است')->send();
                }
            });
    }

    /** روشن/خاموش کردن آیتم با save() مدل (observer کش منو را تازه می‌کند) */
    private static function toggleActiveAction(): Action
    {
        return Action::make('toggleActive')
            ->label(fn (MenuItem $record): string => $record->is_active ? 'غیرفعال کردن' : 'فعال کردن')
            ->icon(fn (MenuItem $record) => $record->is_active ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedEye)
            ->color('gray')
            ->visible(fn (): bool => self::canManage())
            ->action(function (MenuItem $record): void {
                abort_unless(self::canManage(), 403);

                $record->is_active = ! $record->is_active;
                $record->save();
            });
    }

    private function menu(): Menu
    {
        $menu = $this->getOwnerRecord();
        abort_unless($menu instanceof Menu, 404);

        return $menu;
    }

    /** نام مقصد آیتم برای ستون جدول */
    private static function destinationLabel(MenuItem $record): string
    {
        $linkable = $record->linkable;

        return match (true) {
            $linkable instanceof Category => 'دسته: '.$linkable->getTranslation('name', 'fa'),
            $linkable instanceof Page => 'صفحه: '.$linkable->getTranslation('title', 'fa'),
            // دسته یا صفحه‌ی حذف‌شده
            $record->linkable_type !== null => 'مقصد حذف شده است',
            default => (string) $record->url,
        };
    }

    /**
     * @return array<int, string>
     */
    private static function categoryOptions(): array
    {
        return Category::query()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get(['id', 'name', 'parent_id'])
            ->mapWithKeys(fn (Category $category): array => [$category->getKey() => ($category->parent_id !== null ? '└ ' : '').$category->getTranslation('name', 'fa')])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private static function pageOptions(): array
    {
        return Page::query()
            ->orderBy('id')
            ->get(['id', 'title'])
            ->mapWithKeys(fn (Page $page): array => [$page->getKey() => $page->getTranslation('title', 'fa')])
            ->all();
    }

    /** تغییر ترتیب و فعال/غیرفعال با دسترسی menus.update (MenuItemPolicy::manage) */
    private static function canManage(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can('manage', MenuItem::class);
    }
}
