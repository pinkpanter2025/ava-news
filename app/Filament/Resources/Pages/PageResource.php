<?php

namespace App\Filament\Resources\Pages;

use App\Filament\Resources\Pages\Pages\CreatePage;
use App\Filament\Resources\Pages\Pages\EditPage;
use App\Filament\Resources\Pages\Pages\ListPages;
use App\Filament\Support\ArticleRichEditor;
use App\Filament\Support\SeoFields;
use App\Models\Page;
use App\Models\User;
use App\Services\Pages\PageService;
use App\Support\PersianFormat;
use App\Support\Slug;
use BackedEnum;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

/**
 * مدیریت صفحات ثابت (درباره ما، تماس با ما، قوانین و ...)؛ دبیر به بالا، با PagePolicy.
 * متن با همان ویرایشگر و پاک‌سازی HTML اخبار ذخیره می‌شود؛ حذف فقط نرم است و نامک صفحه‌ی حذف‌شده هم اشغال می‌ماند.
 */
class PageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static ?string $slug = 'pages';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentText;

    protected static string|UnitEnum|null $navigationGroup = 'محتوا';

    protected static ?int $navigationSort = 11;

    protected static ?string $modelLabel = 'صفحه';

    protected static ?string $pluralModelLabel = 'صفحات';

    protected static ?string $navigationLabel = 'صفحات';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make('page')
                ->columnSpanFull()
                ->persistTabInQueryString()
                ->tabs([
                    Tab::make('فارسی')->schema(self::localeFields('fa')),
                    Tab::make('انگلیسی')->schema(self::localeFields('en')),
                    Tab::make('تنظیمات')->schema([
                        Toggle::make('is_active')
                            ->label('فعال')
                            ->helperText('صفحه‌ی غیرفعال در سایت نمایش داده نمی‌شود.')
                            ->default(true),
                        Toggle::make('show_contact_form')
                            ->label('نمایش فرم تماس و اطلاعات تماس زیر این صفحه')
                            ->helperText('برای صفحه‌ی «تماس با ما»: فرم (نام، ایمیل، موضوع، پیام، کد امنیتی) و ایمیل، تلفن و نشانی «تنظیمات سایت» زیر متن صفحه می‌آید. پیام‌ها در «پیام‌های تماس» ثبت می‌شوند.')
                            ->default(false),
                    ]),
                ]),
        ]);
    }

    /**
     * فیلدهای یک زبان؛ عنوان و متن فارسی الزامی است و انگلیسی اختیاری.
     *
     * @return list<mixed>
     */
    private static function localeFields(string $locale): array
    {
        $isPersian = $locale === 'fa';
        $dir = $isPersian ? 'rtl' : 'ltr';

        return [
            TextInput::make("title.{$locale}")
                ->label('عنوان')
                ->required($isPersian)
                ->maxLength(255)
                ->extraInputAttributes(['dir' => $dir])
                ->live(onBlur: true)
                // نامک فقط وقتی خودکار پر می‌شود که خالی باشد یا هنوز مقدار خودکار عنوان قبلی را داشته باشد (ویرایش دستی حفظ شود)
                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state) use ($locale): void {
                    $current = (string) $get("slug.{$locale}");

                    if ($current === '' || $current === self::slugify($locale, (string) $old)) {
                        $set("slug.{$locale}", self::slugify($locale, (string) $state));
                    }
                }),
            TextInput::make("slug.{$locale}")
                ->label('نامک (بخش انتهایی آدرس)')
                ->helperText('اگر خالی بماند از عنوان ساخته می‌شود.')
                ->maxLength(Slug::MAX_LENGTH)
                ->extraInputAttributes(['dir' => $dir])
                ->rules([self::uniqueSlugRule($locale)]),
            ArticleRichEditor::make("body.{$locale}")
                ->label('متن صفحه')
                ->required($isPersian)
                ->extraInputAttributes(['dir' => $dir]),
            ...SeoFields::make($locale),
        ];
    }

    public static function table(Table $table): Table
    {
        return $table
            // متن کامل صفحه در فهرست لازم نیست
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->select(['id', 'title', 'slug', 'is_active', 'updated_at', 'deleted_at']))
            ->defaultSort('id')
            ->paginated([25, 50])
            ->columns([
                TextColumn::make('title')
                    ->label('عنوان')
                    ->state(fn (Page $record): string => $record->getTranslation('title', 'fa'))
                    ->description(fn (Page $record): ?string => $record->getTranslation('title', 'en', false) ?: null)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where(function (Builder $inner) use ($search): void {
                        // % و _ در متن جستجو نباید به‌عنوان الگو تعبیر شوند
                        $term = '%'.addcslashes($search, '%_\\').'%';
                        $inner->whereRaw("json_unquote(json_extract(`title`, '$.fa')) collate utf8mb4_unicode_ci like ?", [$term])
                            ->orWhereRaw("json_unquote(json_extract(`title`, '$.en')) collate utf8mb4_unicode_ci like ?", [$term]);
                    })),
                TextColumn::make('slug_fa')
                    ->label('نامک')
                    ->state(fn (Page $record): string => $record->getTranslation('slug', 'fa', false)),
                IconColumn::make('is_active')
                    ->label('فعال')
                    ->boolean(),
                TextColumn::make('updated_at')
                    ->label('آخرین ویرایش')
                    ->state(fn (Page $record): string => PersianFormat::dateTime($record->updated_at)),
            ])
            ->filters([
                TernaryFilter::make('is_active')->label('فعال'),
                TrashedFilter::make()->label('حذف‌شده‌ها')->visible(fn (): bool => self::userCan('restoreAny')),
            ])
            ->recordActions([
                EditAction::make()
                    ->url(fn (Page $record): string => PageResource::getUrl('edit', ['record' => $record])),
                DeleteAction::make()->modalDescription('صفحه حذف نرم می‌شود و نامکش اشغال می‌ماند؛ قابل بازگردانی است.'),
                RestoreAction::make(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('هنوز صفحه‌ای ساخته نشده');
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPages::route('/'),
            'create' => CreatePage::route('/create'),
            'edit' => EditPage::route('/{record}/edit'),
        ];
    }

    /** عنوان فارسی برای عنوان صفحه و مسیر */
    public static function getRecordTitle(?Model $record): string
    {
        return $record instanceof Page ? $record->getTranslation('title', 'fa') : 'صفحه';
    }

    /** خطای نامک تکراری هنگام تایپ (سرور هم در PageService بررسی می‌کند) */
    private static function uniqueSlugRule(string $locale): Closure
    {
        return fn (?Page $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($locale, $record): void {
            $slug = self::slugify($locale, (string) $value);

            if ($slug !== '' && PageService::slugExists($locale, $slug, $record?->getKey())) {
                $fail(PageService::duplicateSlugMessage());
            }
        };
    }

    private static function slugify(string $locale, string $text): string
    {
        return $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
    }

    private static function userCan(string $ability): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, Page::class);
    }
}
