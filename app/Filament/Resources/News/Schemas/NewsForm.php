<?php

namespace App\Filament\Resources\News\Schemas;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Models\Media;
use App\Models\News;
use App\Models\Tag;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\Media\EditorImageStorage;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Services\News\CategoryOptions;
use App\Services\News\NewsFormData;
use App\Services\News\TagService;
use App\Support\PersianFormat;
use App\Support\Slug;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** فرم سه‌تبی خبر: فارسی، انگلیسی، تنظیمات */
class NewsForm
{
    /** طول توصیه‌شده عنوان و توضیح سئو (نویسه) */
    private const SEO_TITLE_RECOMMENDED = 60;

    private const SEO_DESCRIPTION_RECOMMENDED = 160;

    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make('این خبر رد شده است')
                ->description(fn (?News $record): string => 'دلیل رد: '.$record?->reject_reason)
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->visible(fn (?News $record): bool => $record?->status === NewsStatus::Rejected && filled($record->reject_reason))
                ->columnSpanFull(),
            Tabs::make('news')
                ->columnSpanFull()
                ->persistTabInQueryString()
                ->tabs([
                    Tab::make('فارسی')->schema(self::localeFields('fa')),
                    Tab::make('انگلیسی')->schema(self::localeFields('en')),
                    Tab::make('تنظیمات')->schema(self::settingsFields()),
                ]),
        ]);
    }

    /**
     * فیلدهای یک زبان؛ فارسی الزامی و انگلیسی اختیاری است.
     *
     * @return list<mixed>
     */
    private static function localeFields(string $locale): array
    {
        $isPersian = $locale === 'fa';
        $dir = $isPersian ? 'rtl' : 'ltr';

        return [
            TextInput::make("title.{$locale}")
                ->label('تیتر')
                ->required($isPersian ? true : fn (Get $get): bool => self::englishHasContent($get))
                ->maxLength(255)
                ->extraInputAttributes(['dir' => $dir])
                ->live(onBlur: true)
                // نامک را فقط وقتی خودکار پر می‌کنیم که خالی باشد یا هنوز مقدار خودکار تیتر قبلی را داشته باشد (ویرایش دستی حفظ شود)
                ->afterStateUpdated(function (Get $get, Set $set, ?string $old, ?string $state) use ($locale): void {
                    $current = (string) $get("slug.{$locale}");

                    if ($current === '' || $current === self::slugify($locale, (string) $old)) {
                        $set("slug.{$locale}", self::slugify($locale, (string) $state));
                    }
                }),
            TextInput::make("slug.{$locale}")
                ->label('نامک (بخش انتهایی آدرس)')
                ->helperText($isPersian ? 'اگر خالی بماند از تیتر ساخته می‌شود.' : 'اگر خالی بماند از تیتر انگلیسی ساخته می‌شود.')
                ->maxLength(Slug::MAX_LENGTH)
                ->extraInputAttributes(['dir' => $dir])
                ->live(onBlur: true)
                ->afterStateUpdated(fn (Set $set, ?string $state) => $set("slug.{$locale}", self::slugify($locale, (string) $state)))
                ->rules([
                    fn (?News $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($locale, $record): void {
                        $slug = self::slugify($locale, (string) $value);

                        if ($slug !== '' && NewsFormData::slugExists($locale, $slug, $record?->getKey())) {
                            $fail(NewsFormData::duplicateSlugMessage());
                        }
                    },
                ]),
            Textarea::make("lead.{$locale}")
                ->label('لید')
                ->rows(3)
                ->maxLength(600)
                ->extraInputAttributes(['dir' => $dir]),
            RichEditor::make("body.{$locale}")
                ->label('متن خبر')
                ->required($isPersian)
                ->toolbarButtons([
                    ['h2', 'h3'],
                    ['bold', 'italic', 'link'],
                    ['blockquote', 'bulletList', 'orderedList'],
                    ['attachFiles'],
                    ['undo', 'redo'],
                ])
                // تصاویر داخل متن هم از ImageProcessor می‌گذرند (EXIF، سقف پیکسل، WebP، نام تصادفی) و در storage/public می‌مانند
                ->fileAttachmentsDisk(ImageProcessor::DISK)
                ->fileAttachmentsVisibility('public')
                ->fileAttachmentsAcceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
                ->fileAttachmentsMaxSize((int) (ImageProcessor::MAX_BYTES / 1024))
                ->saveUploadedFileAttachmentUsing(function (TemporaryUploadedFile $file, RichEditor $component): string {
                    try {
                        $userId = Filament::auth()->id();

                        return app(EditorImageStorage::class)->store((string) $file->getRealPath(), $userId === null ? null : (int) $userId);
                    } catch (InvalidImageException $exception) {
                        throw ValidationException::withMessages([$component->getStatePath() => $exception->getMessage()]);
                    }
                })
                // شناسه تصویر از مرورگر می‌آید؛ فقط فایل‌های ساخته‌شده توسط خودمان پذیرفته می‌شود
                ->preventFileAttachmentPathTampering(true, fn (string $file): bool => app(EditorImageStorage::class)->isKnownPath($file))
                ->extraInputAttributes(['dir' => $dir]),
            TextInput::make("seo_title.{$locale}")
                ->label('عنوان سئو')
                ->maxLength(255)
                ->live(debounce: 500)
                ->helperText(fn (Get $get): string => self::counterText((string) $get("seo_title.{$locale}"), self::SEO_TITLE_RECOMMENDED))
                ->extraInputAttributes(['dir' => $dir]),
            Textarea::make("seo_description.{$locale}")
                ->label('توضیح سئو')
                ->rows(3)
                ->maxLength(500)
                ->live(debounce: 500)
                ->helperText(fn (Get $get): string => self::counterText((string) $get("seo_description.{$locale}"), self::SEO_DESCRIPTION_RECOMMENDED))
                ->extraInputAttributes(['dir' => $dir]),
        ];
    }

    /** @return list<mixed> */
    private static function settingsFields(): array
    {
        return [
            Text::make(fn (?News $record): string => 'وضعیت فعلی: '.($record?->status->label() ?? 'پیش‌نویس (پس از ذخیره)')),
            Select::make('category_id')
                ->label('دسته')
                ->required()
                ->searchable()
                ->options(fn (?News $record): array => app(CategoryOptions::class)->forSelect($record?->category_id)),
            Select::make('tags')
                ->label('برچسب‌ها')
                ->multiple()
                ->relationship('tags', 'name')
                ->getOptionLabelFromRecordUsing(fn (Tag $tag): string => $tag->getTranslation('name', 'fa'))
                ->searchable(['name->fa', 'name->en'])
                ->createOptionForm([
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
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (is_string($value) && Tag::query()->where('name->fa', trim($value))->exists()) {
                                    $fail('برچسبی با این نام قبلاً ساخته شده است.');
                                }
                            },
                        ]),
                    TextInput::make('name.en')
                        ->label('نام انگلیسی (اختیاری)')
                        ->maxLength(100)
                        ->extraInputAttributes(['dir' => 'ltr']),
                    TextInput::make('slug')
                        ->label('نامک')
                        ->helperText('اگر خالی بماند از نام ساخته می‌شود و در صورت تکراری بودن شماره می‌گیرد.')
                        ->maxLength(100)
                        ->extraInputAttributes(['dir' => 'rtl'])
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                $slug = Slug::persian((string) $value);

                                if ($slug !== '' && Tag::query()->where('slug', $slug)->exists()) {
                                    $fail('این نامک قبلاً برای برچسب دیگری استفاده شده است.');
                                }
                            },
                        ]),
                ])
                ->createOptionUsing(fn (array $data): int => (int) app(TagService::class)->create($data)->getKey()),
            Select::make('type')
                ->label('نوع محتوا')
                ->options(NewsType::options())
                ->default(NewsType::Text->value)
                ->required()
                ->native(false),
            Toggle::make('is_breaking')
                ->label('خبر فوری')
                ->helperText('مدت نمایش به‌عنوان خبر فوری از تنظیم «ساعت خبر فوری» خوانده می‌شود.')
                // خبرنگار این گزینه را نمی‌بیند و سمت سرور هم نادیده گرفته می‌شود (NewsFormData)
                ->visible(fn (): bool => self::managesAll()),
            // فقط دبیر به بالا، فقط در ویرایش خبر منتشرشده‌ی دارای تصویر؛ سمت سرور هم همین قواعد اجبار می‌شود (SliderService)
            Toggle::make('show_in_slider')
                ->label('نمایش در اسلایدر')
                ->helperText(fn (?News $record): string => self::sliderToggleCanBeUsed($record)
                    ? 'روشن شدن خبر را به انتهای اسلایدر صفحه اصلی اضافه می‌کند؛ خاموش کردن فقط آن را از اسلایدر خارج می‌کند.'
                    : 'فقط خبر منتشرشده‌ی دارای تصویر اصلی می‌تواند در اسلایدر باشد.')
                ->visible(fn (?News $record): bool => self::managesAll() && $record?->exists === true)
                ->disabled(fn (?News $record): bool => ! self::sliderToggleCanBeUsed($record)),
            FileUpload::make('featured_image')
                ->label('تصویر اصلی')
                ->helperText('فقط JPG، PNG یا WebP تا ۵ مگابایت. تصویر به WebP تبدیل و در چند اندازه ذخیره می‌شود.')
                ->disk(ImageProcessor::DISK)
                ->visibility('public')
                ->acceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
                ->maxSize((int) (ImageProcessor::MAX_BYTES / 1024))
                // مسیر از مرورگر می‌آید؛ فقط مسیری که یک Media ساخته‌شده توسط خودمان باشد پذیرفته می‌شود
                ->preventFilePathTampering(true, fn (string $file): bool => Media::query()
                    ->where('disk', ImageProcessor::DISK)->where('path', $file)->exists())
                ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): string {
                    try {
                        $userId = Filament::auth()->id();

                        return app(ImageProcessor::class)
                            ->process((string) $file->getRealPath(), $userId === null ? null : (int) $userId)
                            ->path;
                    } catch (InvalidImageException $exception) {
                        throw ValidationException::withMessages(['data.featured_image' => $exception->getMessage()]);
                    }
                })
                // فایل‌های آپلودشده هرگز از storage پاک نمی‌شوند؛ حذف از فرم فقط اتصال را برمی‌دارد
                ->deleteUploadedFileUsing(fn () => null),
            // تصویر بین خبرها مشترک است: فقط آپلودکننده یا دبیر به بالا alt را عوض می‌کند (سمت سرور هم در NewsFormData اجبار می‌شود)
            TextInput::make('featured_alt.fa')
                ->label('متن جایگزین تصویر (فارسی)')
                ->maxLength(255)
                ->disabled(fn (Get $get): bool => ! self::canEditFeaturedAlt($get('featured_image'))),
            TextInput::make('featured_alt.en')
                ->label('متن جایگزین تصویر (انگلیسی)')
                ->maxLength(255)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->disabled(fn (Get $get): bool => ! self::canEditFeaturedAlt($get('featured_image'))),
            DateTimePicker::make('published_at')
                ->label('تاریخ و ساعت انتشار')
                ->jalali()
                ->seconds(false)
                ->visible(fn (): bool => self::managesAll())
                ->rules([
                    fn (?News $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($record): void {
                        if (blank($value)) {
                            return;
                        }

                        $isFuture = Carbon::parse((string) $value)->isFuture();

                        if ($record?->status === NewsStatus::Scheduled && ! $isFuture) {
                            $fail('برای خبر زمان‌بندی‌شده، تاریخ انتشار باید در آینده باشد.');
                        }
                        if ($record?->status === NewsStatus::Published && $isFuture) {
                            $fail('تاریخ انتشار خبر منتشرشده نمی‌تواند در آینده باشد.');
                        }
                    },
                ]),
            // فقط دبیر به بالا نویسنده را عوض می‌کند؛ برای خبرنگار پنهان است و سمت سرور هم اجبار می‌شود
            Select::make('author_id')
                ->label('نویسنده')
                ->relationship(
                    'author',
                    'name',
                    fn (Builder $query) => $query
                        ->where('is_active', true)
                        ->whereHas('roles', fn (Builder $roles) => $roles->whereIn('name', self::staffRoles())),
                )
                ->searchable()
                ->preload()
                ->default(fn () => Filament::auth()->id())
                ->visible(fn (): bool => self::managesAll()),
        ];
    }

    /** کلید اسلایدر فقط برای خبر منتشرشده‌ی دارای تصویر اصلی قابل استفاده است */
    private static function sliderToggleCanBeUsed(?News $record): bool
    {
        return $record !== null
            && $record->status === NewsStatus::Published
            && $record->featured_media_id !== null;
    }

    /** آیا کاربر فعلی پنل دبیر یا بالاتر است؟ */
    private static function managesAll(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && NewsPolicy::managesAll($user);
    }

    /**
     * آیا کاربر فعلی می‌تواند alt تصویر انتخاب‌شده را ویرایش کند؟
     * تصویری که هنوز انتخاب نشده یا رکوردش پیدا نشود چیزی برای محافظت ندارد (سمت سرور خودش رد می‌کند).
     */
    private static function canEditFeaturedAlt(mixed $imageState): bool
    {
        $user = Filament::auth()->user();
        $path = is_array($imageState) ? (reset($imageState) ?: null) : $imageState;

        if (! $user instanceof User) {
            return false;
        }

        if (! is_string($path) || $path === '') {
            return true;
        }

        $media = Media::query()->where('disk', ImageProcessor::DISK)->where('path', $path)->first(['id', 'uploaded_by']);

        return $media === null || NewsFormData::canEditAlt($media, $user);
    }

    /** @return list<string> */
    private static function staffRoles(): array
    {
        /** @var list<string> */
        return config('admin.staff_roles', []);
    }

    private static function slugify(string $locale, string $text): string
    {
        return $locale === 'fa' ? Slug::persian($text) : Slug::english($text);
    }

    /** شمارنده نویسه با رنگ‌نیافته: توصیه است، نه الزام */
    private static function counterText(string $value, int $recommended): string
    {
        $length = mb_strlen($value);
        $text = PersianFormat::number($length).' از '.PersianFormat::number($recommended).' نویسه توصیه‌شده';

        return $length > $recommended ? $text.' (بیشتر از حد توصیه‌شده)' : $text;
    }

    /** اگر هر فیلد انگلیسی پر شده باشد تیتر انگلیسی هم لازم است */
    private static function englishHasContent(Get $get): bool
    {
        foreach (['lead', 'seo_title', 'seo_description', 'slug'] as $field) {
            if (filled($get("{$field}.en"))) {
                return true;
            }
        }

        $body = $get('body.en');

        return is_string($body) && ! NewsFormData::isBlankHtml($body);
    }
}
