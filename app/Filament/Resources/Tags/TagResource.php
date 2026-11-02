<?php

namespace App\Filament\Resources\Tags;

use App\Filament\Resources\Tags\Pages\ManageTags;
use App\Models\Tag;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\News\TagMerger;
use App\Services\News\TagService;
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
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * مدیریت برچسب‌ها (فقط دبیر به بالا؛ دسترسی‌ها با TagPolicy).
 * قواعد (نامک، قفل حذف، ادغام) در TagService و TagMerger اجبار می‌شود، نه فقط در فرم.
 */
class TagResource extends Resource
{
    protected static ?string $model = Tag::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 4;

    protected static ?string $modelLabel = 'برچسب';

    protected static ?string $pluralModelLabel = 'برچسب‌ها';

    protected static ?string $navigationLabel = 'برچسب‌ها';

    /** سقف نتیجه جستجوی برچسب مقصد در ادغام */
    private const MERGE_SEARCH_LIMIT = 50;

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name.fa')
                ->label('نام فارسی')
                ->required()
                ->maxLength(100)
                ->live(onBlur: true)
                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state): void {
                    if ((string) $get('slug') === '' || $get('slug') === Slug::persian((string) $old)) {
                        $set('slug', Slug::persian((string) $state));
                    }
                })
                ->rules([
                    fn (?Tag $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        $duplicate = is_string($value) && Tag::query()
                            ->where('name->fa', trim($value))
                            ->when($record?->exists, fn (Builder $query) => $query->whereKeyNot($record?->getKey()))
                            ->exists();

                        if ($duplicate) {
                            $fail('برچسبی با این نام قبلاً ساخته شده است.');
                        }
                    },
                ]),
            TextInput::make('slug')
                ->label('نامک فارسی')
                ->helperText('اگر خالی بماند از نام ساخته می‌شود و در صورت تکراری بودن شماره می‌گیرد.')
                ->maxLength(100)
                ->rules([self::uniqueSlugRule('slug', 'persian')]),
            TextInput::make('name.en')
                ->label('نام انگلیسی (اختیاری)')
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr']),
            TextInput::make('slug_en')
                ->label('نامک انگلیسی (اختیاری)')
                ->helperText('فقط وقتی نام انگلیسی هست؛ اگر خالی بماند از نام انگلیسی ساخته می‌شود.')
                ->maxLength(100)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->rules([self::uniqueSlugRule('slug_en', 'english')]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            // شمارش خبر با یک کوئری برای کل صفحه (بدون N+1)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->withCount('news'))
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100])
            ->defaultPaginationPageOption(25)
            ->columns([
                TextColumn::make('name')
                    ->label('نام')
                    ->state(fn (Tag $record): string => $record->getTranslation('name', 'fa'))
                    ->description(fn (Tag $record): ?string => $record->getTranslation('name', 'en', false) ?: null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->scopes(['searchTerm' => [$search]])),
                TextColumn::make('slug')->label('نامک'),
                TextColumn::make('slug_en')->label('نامک انگلیسی')->placeholder('—'),
                TextColumn::make('news_count')
                    ->label('تعداد خبر')
                    ->state(fn (Tag $record): string => PersianFormat::number((int) $record->getAttribute('news_count')))
                    ->sortable(),
            ])
            ->recordActions([
                EditAction::make()
                    ->modalHeading('ویرایش برچسب')
                    ->mutateRecordDataUsing(function (array $data, Tag $record): array {
                        // attributesToArray فقط ترجمه زبان فعلی را می‌دهد؛ فرم هر دو زبان را لازم دارد
                        $data['name'] = $record->getTranslations('name');

                        return $data;
                    })
                    ->using(function (Model $record, array $data, EditAction $action): Model {
                        try {
                            return app(TagService::class)->update(self::asTag($record), $data);
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return $record;
                        }
                    }),
                self::mergeAction(),
                DeleteAction::make()
                    ->modalDescription('برچسب دارای خبر حذف نمی‌شود؛ برای برچسب تکراری از «ادغام» استفاده کنید.')
                    ->using(function (Model $record, DeleteAction $action): bool {
                        try {
                            app(TagService::class)->delete(self::asTag($record));
                        } catch (AdminActionException $exception) {
                            // پیام روشن دلیل به‌جای پیام کلی «حذف نشد»
                            $action->failureNotificationTitle($exception->getMessage());

                            return false;
                        }

                        return true;
                    }),
            ])
            ->toolbarActions([
                CreateAction::make()
                    ->label('برچسب جدید')
                    ->modalHeading('برچسب جدید')
                    ->using(function (array $data, CreateAction $action): Model {
                        try {
                            return app(TagService::class)->create($data);
                        } catch (AdminActionException $exception) {
                            Notification::make()->danger()->title('ذخیره نشد')->body($exception->getMessage())->send();
                            $action->halt();

                            return new Tag;
                        }
                    })
                    ->successNotificationTitle('برچسب ساخته شد'),
                BulkActionGroup::make([
                    self::bulkDeleteAction(),
                ]),
            ])
            ->emptyStateHeading('هنوز برچسبی ساخته نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageTags::route('/'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Tag ? $record->getTranslation('name', 'fa') : 'برچسب';
    }

    /**
     * ادغام: خبرهای این برچسب به برچسب مقصد می‌روند و این برچسب حذف می‌شود (همه در یک تراکنش، با لاگ فعالیت).
     */
    private static function mergeAction(): Action
    {
        return Action::make('merge')
            ->label('ادغام در برچسب دیگر')
            ->icon(Heroicon::OutlinedArrowsPointingIn)
            ->color('warning')
            ->modalHeading(fn (Tag $record): string => 'ادغام «'.$record->getTranslation('name', 'fa').'» در برچسب دیگر')
            ->modalDescription('خبرهای این برچسب به برچسب مقصد منتقل می‌شوند (بدون تکرار) و این برچسب حذف می‌شود.')
            ->modalSubmitActionLabel('ادغام')
            ->visible(fn (Tag $record): bool => self::userCan('merge', $record))
            ->schema([
                Select::make('target_id')
                    ->label('برچسب مقصد')
                    ->required()
                    ->searchable()
                    ->getSearchResultsUsing(fn (string $search, Tag $record): array => Tag::query()
                        ->searchTerm($search)
                        ->whereKeyNot($record->getKey())
                        ->orderBy('id')
                        ->limit(self::MERGE_SEARCH_LIMIT)
                        ->get(['id', 'name'])
                        ->mapWithKeys(fn (Tag $tag): array => [$tag->getKey() => $tag->getTranslation('name', 'fa')])
                        ->all())
                    ->getOptionLabelUsing(fn (mixed $value): ?string => Tag::query()->find((int) $value, ['id', 'name'])?->getTranslation('name', 'fa')),
            ])
            ->action(function (Tag $record, array $data): void {
                $actor = Filament::auth()->user();

                try {
                    abort_unless($actor instanceof User, 403);

                    $target = Tag::query()->find((int) ($data['target_id'] ?? 0));
                    if ($target === null) {
                        throw new AdminActionException('برچسب مقصد معتبر نیست.');
                    }

                    $moved = app(TagMerger::class)->merge($record, $target, $actor);
                } catch (AdminActionException $exception) {
                    Notification::make()->danger()->title('ادغام انجام نشد')->body($exception->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('ادغام انجام شد')
                    ->body(PersianFormat::number($moved).' خبر به «'.$target->getTranslation('name', 'fa').'» منتقل شد.')
                    ->send();
            });
    }

    /** حذف گروهی با گزارش دلیل هر برچسب ردشده */
    private static function bulkDeleteAction(): BulkAction
    {
        return BulkAction::make('delete')
            ->label('حذف انتخاب‌شده‌ها')
            ->icon(Heroicon::OutlinedTrash)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('برچسب دارای خبر حذف نمی‌شود و دلیلش گزارش می‌شود.')
            ->visible(fn (): bool => self::userCan('deleteAny'))
            ->deselectRecordsAfterCompletion()
            ->action(function (Collection $records): void {
                abort_unless(self::userCan('deleteAny'), 403);

                /** @var Collection<int, Tag> $records */
                $result = app(TagService::class)->deleteMany($records);

                $failed = count($result['failed']);
                $notification = Notification::make()
                    ->title(PersianFormat::number($result['deleted']).' برچسب حذف شد'.($failed > 0 ? ' و '.PersianFormat::number($failed).' برچسب حذف نشد' : ''))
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

    /** خطای نامک تکراری هنگام تایپ (سرور هم در TagService بررسی می‌کند) */
    private static function uniqueSlugRule(string $column, string $kind): Closure
    {
        return fn (?Tag $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($column, $kind, $record): void {
            $slug = $kind === 'persian' ? Slug::persian((string) $value) : Slug::english((string) $value);

            $exists = $slug !== '' && Tag::query()
                ->where($column, $slug)
                ->when($record?->exists, fn (Builder $query) => $query->whereKeyNot($record?->getKey()))
                ->exists();

            if ($exists) {
                $fail(TagService::duplicateSlugMessage());
            }
        };
    }

    private static function userCan(string $ability, ?Tag $record = null): bool
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return $record === null ? $user->can($ability, Tag::class) : $user->can($ability, $record);
    }

    private static function asTag(Model $record): Tag
    {
        abort_unless($record instanceof Tag, 404);

        return $record;
    }
}
