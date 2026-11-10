<?php

namespace App\Filament\Resources\Categories;

use App\Enums\CategoryHomeStyle;
use App\Filament\Resources\Categories\Pages\ManageCategories;
use App\Models\Category;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Categories\CategoryService;
use App\Support\PersianFormat;
use App\Support\Slug;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * مدیریت دسته‌ها (فقط دبیر به بالا؛ دسترسی‌ها با CategoryPolicy).
 *
 * نمایش درختی: ساده و بدون بسته اضافه، با مرتب‌سازی «والد، بعد فرزندان او» و تورفتگی در نام.
 * عمق دو سطح است؛ همه قواعد (والد، نامک، حذف) در CategoryService اجبار می‌شود، نه فقط در فرم.
 */
class CategoryResource extends Resource
{
    protected static ?string $model = Category::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleGroup;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 3;

    protected static ?string $modelLabel = 'دسته';

    protected static ?string $pluralModelLabel = 'دسته‌ها';

    protected static ?string $navigationLabel = 'دسته‌ها';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name.fa')
                ->label('نام فارسی')
                ->required()
                ->maxLength(100)
                ->live(onBlur: true)
                // نامک را فقط وقتی خودکار پر می‌کنیم که خالی باشد یا هنوز مقدار خودکار نام قبلی را داشته باشد
                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                    $current = (string) $get('slug.fa');

                    if ($current === '' || $current === Slug::persian((string) $old)) {
                        $set('slug.fa', Slug::persian((string) $state));
                    }
                }),
            TextInput::make('slug.fa')
                ->label('نامک فارسی')
                ->helperText('اگر خالی بماند از نام ساخته می‌شود.')
                ->maxLength(Slug::MAX_LENGTH)
                ->rules([self::uniqueSlugRule('fa')]),
            TextInput::make('name.en')
                ->label('نام انگلیسی (اختیاری)')
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                    $current = (string) $get('slug.en');

                    if ($current === '' || $current === Slug::english((string) $old)) {
                        $set('slug.en', Slug::english((string) $state));
                    }
                }),
            TextInput::make('slug.en')
                ->label('نامک انگلیسی')
                ->helperText('اگر خالی بماند از نام انگلیسی ساخته می‌شود.')
                ->maxLength(Slug::MAX_LENGTH)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rules([self::uniqueSlugRule('en')]),
            Select::make('parent_id')
                ->label('دسته والد')
                ->placeholder('بدون والد (دسته اصلی)')
                ->options(fn (?Category $record): array => app(CategoryService::class)->parentOptions($record))
                ->native(false)
                ->searchable()
                ->helperText('حداکثر دو سطح: فقط دسته اصلی می‌تواند والد باشد.')
                // دسته‌ای که زیردسته دارد زیردسته‌ی دسته دیگر نمی‌شود (عمق دو سطح)
                ->disabled(fn (?Category $record): bool => $record?->exists === true && $record->children()->withTrashed()->exists()),
            Select::make('home_style')
                ->label('سبک نمایش در صفحه اصلی')
                ->placeholder('خودکار')
                ->options(CategoryHomeStyle::options())
                ->native(false)
                ->helperText('اگر خالی (خودکار) باشد، بلوک‌ها یکی در میان سبک «خبر شاخص + فهرست» و «خبر بزرگ + دو کارت بلند» می‌گیرند. انتخاب شما همیشه اولویت دارد.'),
            Toggle::make('is_active')
                ->label('فعال')
                ->helperText('با غیرفعال شدن یک دسته اصلی، زیردسته‌هایش هم در سایت پنهان می‌شوند (وضعیت خودشان تغییر نمی‌کند).')
                ->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query
                ->with('parent:id,name,is_active')
                // شمارش خبر با یک کوئری برای کل صفحه (بدون N+1)
                ->withCount('news'))
            // ترتیب درختی: گروه والد (به ترتیب والدها)، بعد خود والد، بعد فرزندانش به ترتیب sort_order.
            // چرا defaultSort و نه modifyQueryUsing: ترتیب فقط هنگام نمایش اعمال شود و به کوئری‌های دیگر جدول نشت نکند.
            ->defaultSort(fn (Builder $query): Builder => $query
                ->orderByRaw('COALESCE((select p.sort_order from categories p where p.id = categories.parent_id), categories.sort_order)')
                ->orderByRaw('COALESCE(categories.parent_id, categories.id)')
                ->orderByRaw('categories.parent_id IS NOT NULL')
                ->orderBy('categories.sort_order')
                ->orderBy('categories.id'))
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(50)
            // ترتیب فقط با دکمه‌های «بالا/پایین» درون هم‌والدها عوض می‌شود؛ reorder سراسری Filament عمداً خاموش است
            // (آرایه‌ی شناسه از مرورگر می‌آید و ترتیب والد و فرزند را خراب می‌کرد). ببینید CategoryService::move
            ->columns([
                TextColumn::make('name')
                    ->label('نام')
                    ->state(fn (Category $record): string => ($record->parent_id !== null ? '└ ' : '').$record->getTranslation('name', 'fa'))
                    ->description(fn (Category $record): ?string => $record->getTranslation('name', 'en', false) ?: null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $inner) use ($search): void {
                        // % و _ در متن جستجو نباید به‌عنوان الگو تعبیر شوند
                        $term = '%'.addcslashes($search, '%_\\').'%';
                        $inner->whereRaw("json_unquote(json_extract(`name`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                            ->orWhereRaw("json_unquote(json_extract(`name`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]);
                    })),
                TextColumn::make('parent')
                    ->label('والد')
                    ->state(fn (Category $record): ?string => $record->parent?->getTranslation('name', 'fa'))
                    ->placeholder('—'),
                TextColumn::make('slug_fa')
                    ->label('نامک')
                    ->state(fn (Category $record): string => $record->getTranslation('slug', 'fa', false)),
                TextColumn::make('news_count')
                    ->label('تعداد خبر')
                    ->state(fn (Category $record): string => PersianFormat::number((int) $record->getAttribute('news_count')))
                    ->sortable(),
                TextColumn::make('visibility')
                    ->label('وضعیت')
                    ->badge()
                    ->state(fn (Category $record): string => self::visibilityLabel($record))
                    ->color(fn (string $state): string => match ($state) {
                        'فعال' => 'success',
                        'مخفی (والد غیرفعال)' => 'warning',
                        default => 'gray',
                    }),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('فعال'),
                TrashedFilter::make()->label('حذف‌شده‌ها')->visible(fn (): bool => self::userCan('restoreAny')),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('ویرایش دسته')
                    ->mutateRecordDataUsing(function (array $data, Category $record): array {
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد
                        $data['name'] = $record->getTranslations('name');
                        $data['slug'] = $record->getTranslations('slug');

                        return $data;
                    })
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        return self::guarded($action, fn (): Category => app(CategoryService::class)->update(self::asCategory($record), $data), $record);
                    }),
                self::moveAction('up'),
                self::moveAction('down'),
                self::toggleActiveAction(),
                DeleteAction::make()
                    ->modalDescription('اگر دسته خبر یا زیردسته داشته باشد حذف نمی‌شود.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            app(CategoryService::class)->delete(self::asCategory($record));
                        } catch (AdminActionException $exception) {
                            // پیام روشن دلیل (دارای خبر / زیردسته) به‌جای پیام کلی «حذف نشد»
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
                RestoreAction::make(),
                ForceDeleteAction::make()
                    ->using(function (Model $record, ForceDeleteAction $action): bool {
                        try {
                            app(CategoryService::class)->forceDelete(self::asCategory($record));
                        } catch (AdminActionException $exception) {
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('دسته جدید')
                    ->modalHeading('دسته جدید')
                    ->using(function (array $data, CreateAction $action): Model {
                        return self::guarded($action, fn (): Category => app(CategoryService::class)->create($data));
                    })
                    ->successNotificationTitle('دسته ساخته شد'),
                BulkActionGroup::make([
                    self::bulkDeleteAction(),
                ]),
            ])
            ->emptyStateHeading('هنوز دسته‌ای ساخته نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageCategories::route('/'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Category ? $record->getTranslation('name', 'fa') : 'دسته';
    }

    /**
     * جابه‌جایی یک جا بالا/پایین در میان هم‌والدها (دسته اصلی بین دسته‌های اصلی، زیردسته زیر والد خودش).
     * فقط کلید رکورد و جهت از کاربر می‌آید؛ ترتیب جدید را سرور محاسبه می‌کند، پس درخواست دستکاری‌شده ترتیب را خراب نمی‌کند.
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
            ->visible(fn (Category $record): bool => ! $record->trashed() && self::userCan('reorder'))
            ->action(function (Category $record) use ($direction): void {
                abort_unless(self::userCan('reorder'), 403);

                if (! app(CategoryService::class)->move($record, $direction)) {
                    Notification::make()->warning()->title($direction === 'up' ? 'این دسته از قبل اول گروه خود است' : 'این دسته از قبل آخر گروه خود است')->send();
                }
            });
    }

    /**
     * روشن/خاموش کردن دسته با save() مدل (observer کش سایت را تازه می‌کند).
     * زیردسته‌ها دست نمی‌خورند؛ مخفی شدنشان با scope عمومی Category::publiclyVisible است.
     */
    private static function toggleActiveAction(): Action
    {
        return Action::make('toggleActive')
            ->label(fn (Category $record): string => $record->is_active ? 'غیرفعال کردن' : 'فعال کردن')
            ->icon(fn (Category $record) => $record->is_active ? Heroicon::OutlinedEyeSlash : Heroicon::OutlinedEye)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription(fn (Category $record): ?string => $record->is_active && $record->parent_id === null
                ? 'زیردسته‌های این دسته هم تا زمان فعال شدن دوباره در سایت پنهان می‌شوند.'
                : null)
            ->visible(fn (Category $record): bool => ! $record->trashed() && self::userCan('update', $record))
            ->action(function (Category $record): void {
                abort_unless(self::userCan('update', $record), 403);

                app(CategoryService::class)->setActive($record, ! $record->is_active);

                Notification::make()->success()->title($record->is_active ? 'دسته فعال شد' : 'دسته غیرفعال شد')->send();
            });
    }

    /**
     * حذف گروهی با گزارش دلیل هر دسته‌ی ردشده (دسته‌ی دارای خبر یا زیردسته بقیه را متوقف نمی‌کند).
     */
    private static function bulkDeleteAction(): BulkAction
    {
        return BulkAction::make('delete')
            ->label('حذف انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('دسته‌ای که خبر یا زیردسته دارد حذف نمی‌شود و دلیلش گزارش می‌شود.')
            ->visible(fn (): bool => self::userCan('deleteAny'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                abort_unless(self::userCan('deleteAny'), 403);

                /** @var Collection<int, Category> $records */
                $result = app(CategoryService::class)->deleteMany($records);

                $failed = count($result['failed']);
                $notification = Notification::make()
                    ->title(PersianFormat::number($result['deleted']).' دسته حذف شد'.($failed > 0 ? ' و '.PersianFormat::number($failed).' دسته حذف نشد' : ''))
                    ->color($failed === 0 ? 'success' : ($result['deleted'] === 0 ? 'danger' : 'warning'));

                if ($failed > 0) {
                    $notification->body(implode("\n", array_map(
                        fn (array $failure): string => $failure['name'].': '.$failure['reason'],
                        array_slice($result['failed'], 0, 8),
                    )));
                }

                $notification->send();
            });
    }

    /**
     * اجرای سرویس با تبدیل خطای فارسی به اعلان و باز ماندن مودال.
     *
     * @param  Closure(): Category  $operation
     */
    private static function guarded(Action $action, Closure $operation, ?Model $fallback = null): Model
    {
        try {
            return $operation();
        } catch (AdminActionException $exception) {
            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
            $action->halt();

            return $fallback ?? new Category;
        }
    }

    /** خطای نامک تکراری هنگام تایپ (سرور هم در CategoryService بررسی می‌کند) */
    private static function uniqueSlugRule(string $locale): Closure
    {
        return fn (?Category $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($locale, $record): void {
            $slug = $locale === 'fa' ? Slug::persian((string) $value) : Slug::english((string) $value);

            if ($slug !== '' && CategoryService::slugExists($locale, $slug, $record?->getKey())) {
                $fail(CategoryService::duplicateSlugMessage());
            }
        };
    }

    /** بررسی دسترسی کاربر فعلی پنل با Policy (با رکورد، یا بدون رکورد برای دسترسی‌های کلی مثل deleteAny و reorder) */
    private static function userCan(string $ability, ?Category $record = null): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $record === null ? $user->can($ability, Category::class) : $user->can($ability, $record);
    }

    private static function visibilityLabel(Category $record): string
    {
        if (! $record->is_active) {
            return 'غیرفعال';
        }

        return $record->isPubliclyVisible() ? 'فعال' : 'مخفی (والد غیرفعال)';
    }

    private static function asCategory(Model $record): Category
    {
        abort_unless($record instanceof Category, 404);

        return $record;
    }
}
