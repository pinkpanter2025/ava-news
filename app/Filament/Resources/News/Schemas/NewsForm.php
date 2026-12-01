<?php

namespace App\Filament\Resources\News\Schemas;

use App\Enums\NewsStatus;
use App\Enums\NewsType;
use App\Filament\Support\ArticleRichEditor;
use App\Filament\Support\SeoFields;
use App\Filament\Support\SeoSuggestionAction;
use App\Models\Media;
use App\Models\News;
use App\Models\Tag;
use App\Models\User;
use App\Policies\NewsPolicy;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Services\News\CategoryOptions;
use App\Services\News\NewsFormData;
use App\Services\News\TagService;
use App\Services\Seo\NewsSeoInputFactory;
use App\Services\Seo\NewsSettingsSeoAnalyzer;
use App\Services\Seo\SeoAnalyzer;
use App\Support\NewsSource;
use App\Support\Slug;
use Closure;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\RichEditor\RichContentRenderer;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/** فرم سه‌تبی خبر: فارسی، انگلیسی، تنظیمات */
class NewsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Callout::make('این خبر رد شده است')
                ->description(fn (?News $record): string => 'دلیل رد: '.$record?->reject_reason)
                ->danger()
                ->icon(Heroicon::OutlinedExclamationTriangle)
                ->visible(fn (?News $record): bool => $record?->status === NewsStatus::Rejected && filled($record->reject_reason))
                ->columnSpanFull(),
            Callout::make('متن خام منبع – نیاز به بازنویسی')
                ->description('این خبر متن اصلی منبع (RSS) است و هنوز بازنویسی نشده؛ انتشار و زمان‌بندی آن غیرفعال است. تا بازنویسی با هوش مصنوعی واقعی یا بازنویسی دستی (تیک «متن را کامل بازنویسی کردم» در تب تنظیمات) قفل برداشته نمی‌شود.')
                ->danger()
                ->icon(Heroicon::OutlinedLockClosed)
                ->visible(fn (?News $record): bool => (bool) $record?->is_raw_source)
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

        $fields = [
            // کلید نسخه انگلیسی بالای تب انگلیسی؛ سایت عمومی فقط خبرهای روشن را در نسخه انگلیسی نشان می‌دهد
            ...($isPersian ? [] : [
                Toggle::make('en_enabled')
                    ->label('نسخه انگلیسی')
                    ->helperText('روشن: تیتر و متن انگلیسی اجباری است و خبر در نسخه انگلیسی سایت نمایش داده می‌شود. خاموش: تب انگلیسی اختیاری است.')
                    ->live(),
            ]),
            TextInput::make("kicker.{$locale}")
                ->label('روتیتر (اختیاری)')
                ->helperText('عنوان کوتاه بالای تیتر، مثلاً «گزارش ویژه».')
                ->maxLength(120)
                ->extraInputAttributes(['dir' => $dir]),
            TextInput::make("title.{$locale}")
                ->label('تیتر')
                ->required($isPersian ? true : fn (Get $get): bool => (bool) $get('en_enabled') || self::englishHasContent($get))
                ->maxLength(255)
                ->extraInputAttributes(['dir' => $dir])
                ->live(debounce: 800)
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
                ->live(debounce: 800)
                ->extraInputAttributes(['dir' => $dir]),
            ArticleRichEditor::make("body.{$locale}")
                ->label('متن خبر')
                ->live(debounce: 1500)
                ->required($isPersian ? true : fn (Get $get): bool => (bool) $get('en_enabled'))
                ->extraInputAttributes(['dir' => $dir]),
            TextInput::make("focus_keyword.{$locale}")
                ->label('کلمه کلیدی اصلی')
                ->helperText('یک کلمه یا عبارت کوتاه که کاربران جستجو می‌کنند؛ نوار سئو بر اساس آن امتیاز می‌دهد.')
                ->maxLength(100)
                ->live(debounce: 600)
                ->extraInputAttributes(['dir' => $dir]),
            ...SeoFields::make($locale),
        ];

        // فرم اصلی (دو سوم) + نوار سئوی زنده‌ی همین زبان در ستون کناری (یک سوم)
        return [
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Group::make($fields)->columnSpan(['lg' => 2]),
                Group::make([self::seoSuggestionButton($locale), self::seoBar($locale)])->columnSpan(['lg' => 1]),
            ]),
        ];
    }

    /**
     * دکمه‌ی «پیشنهاد سئو با هوش مصنوعی» کنار نوار سئو. چرا هر زبان جدا: پیشنهاد به زبان همان تب ساخته می‌شود.
     * نسخه‌ی انگلیسی فقط وقتی «نسخه انگلیسی» روشن است دکمه دارد.
     */
    private static function seoSuggestionButton(string $locale): Actions
    {
        return Actions::make([
            SeoSuggestionAction::make(
                $locale,
                fn (Get $get): array => self::suggestionInput($get, $locale),
                fn (Get $get): bool => self::canEditFeaturedAlt($get('featured_image')),
            ),
        ])->key('seoSuggest_'.$locale)->visible(fn (Get $get): bool => $locale === 'fa' || (bool) $get('en_enabled'));
    }

    /**
     * ورودی پیشنهاد سئو از فرم: تیتر، لید، متن (HTML) و نام برچسب‌های انتخاب‌شده.
     *
     * @return array<string, mixed>
     */
    private static function suggestionInput(Get $get, string $locale): array
    {
        $state = self::formState($get);
        $tagIds = array_filter((array) ($state['tags'] ?? []), 'is_scalar');

        return [
            'title' => (string) data_get($state, "title.{$locale}", ''),
            'lead' => (string) data_get($state, "lead.{$locale}", ''),
            'body' => (string) data_get($state, "body.{$locale}", ''),
            'tag_names' => $tagIds === [] ? [] : Tag::query()->whereKey($tagIds)->get()->map(fn (Tag $tag): string => $tag->getTranslation('name', 'fa'))->all(),
        ];
    }

    /**
     * نوار سئوی زنده. با هر تغییر فیلدهای live دوباره رندر می‌شود؛ تحلیل خالص و سبک است (SeoAnalyzer)
     * و هیچ کوئری دیتابیسی ندارد. نسخه‌ی انگلیسی فقط وقتی «نسخه انگلیسی» روشن است نشان داده می‌شود.
     */
    private static function seoBar(string $locale): View
    {
        return View::make('filament.admin.seo-bar')
            ->viewData(function (Get $get) use ($locale): array {
                $enabled = $locale === 'fa' || (bool) $get('en_enabled');

                return [
                    'locale' => $locale,
                    'enabled' => $enabled,
                    'report' => $enabled ? app(SeoAnalyzer::class)->analyze(app(NewsSeoInputFactory::class)->fromFormState(self::formState($get), $locale)) : null,
                    'scope' => '',
                ];
            });
    }

    /** نوار تنظیمات فقط فیلدهایی را می‌سنجد که روی داده‌ی ساختاریافته، برچسب یا تصویر اثر دارند. */
    private static function settingsSeoBar(string $locale): View
    {
        return View::make('filament.admin.seo-bar')
            ->viewData(function (Get $get) use ($locale): array {
                $enabled = $locale === 'fa' || (bool) $get('en_enabled');
                $state = self::formState($get);
                foreach (['category_id', 'type', 'status', 'author_id', 'published_at'] as $field) {
                    $state[$field] = $get($field);
                }

                return [
                    'locale' => $locale,
                    'enabled' => $enabled,
                    'report' => $enabled ? app(NewsSettingsSeoAnalyzer::class)->analyze($state, $locale) : null,
                    'scope' => 'تنظیمات',
                ];
            });
    }

    /**
     * state لازم برای تحلیل سئو از فیلدهای فرم (هر کدام جدا با $get، چون $get کل فرم را یک‌جا نمی‌دهد).
     * متن ویرایشگر ممکن است آرایه‌ی TipTap باشد؛ به HTML تبدیل می‌شود.
     *
     * @return array<string, mixed>
     */
    private static function formState(Get $get): array
    {
        $state = [];
        foreach (['title', 'lead', 'slug', 'seo_title', 'seo_description', 'focus_keyword', 'featured_alt'] as $field) {
            $state[$field] = $get($field);
        }

        $body = $get('body');
        $state['body'] = is_array($body)
            ? array_map(fn (mixed $value): mixed => is_array($value) ? RichContentRenderer::make($value)->toHtml() : $value, $body)
            : [];
        $state['featured_image'] = $get('featured_image');
        $state['tags'] = $get('tags');

        return $state;
    }

    /** @return list<mixed> */
    private static function settingsFields(): array
    {
        $fields = [
            Text::make(fn (?News $record): string => 'وضعیت فعلی: '.($record?->status->label() ?? 'پیش‌نویس (پس از ذخیره)')),
            // نوع منبع (دستی، RSS با نام فید، بکاپ، اکسل)؛ خبر جدید هنوز ذخیره نشده و دستی است
            Text::make(fn (?News $record): string => 'نوع منبع: '.($record?->exists ? NewsSource::labelFor($record) : NewsSource::options()[NewsSource::MANUAL])),
            // برداشتن قفل «متن خام منبع» (فقط دبیر به بالا)؛ در لاگ فعالیت ثبت می‌شود
            Checkbox::make('raw_source_rewritten')
                ->label('متن را کامل بازنویسی کردم')
                ->helperText('با تیک و ذخیره، قفل «متن خام منبع» برداشته می‌شود و خبر مثل بقیه قابل تأیید و انتشار است. فقط وقتی تیک بزنید که متن را واقعاً از نو نوشته‌اید.')
                ->dehydrated()
                ->visible(fn (?News $record): bool => (bool) $record?->is_raw_source && (bool) Filament::auth()->user()?->can('news.publish')),
            // لینک منبع خبر خودکار: فقط برای دبیر به بالا و فقط در پنل (در سایت عمومی هرگز نمی‌آید)
            Text::make(fn (?News $record): HtmlString => new HtmlString(
                'منبع خبر (فقط برای مدیران): <a href="'.e((string) $record?->source_url).'" target="_blank" rel="noopener noreferrer nofollow" dir="ltr">'.e((string) $record?->source_url).'</a>',
            ))->visible(fn (?News $record): bool => $record?->source_url !== null
                && $record->source_url !== ''
                && (bool) Filament::auth()->user()?->can('news.publish')),
            Select::make('category_id')
                ->label('دسته')
                ->required()
                ->live()
                ->searchable()
                ->options(fn (?News $record): array => app(CategoryOptions::class)->forSelect($record?->category_id)),
            Select::make('tags')
                ->label('برچسب‌ها')
                ->multiple()
                ->live()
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
                ->live()
                ->required()
                ->native(false),
            Toggle::make('is_breaking')
                ->label('خبر فوری')
                ->helperText('مدت نمایش به‌عنوان خبر فوری از تنظیم «ساعت خبر فوری» خوانده می‌شود.')
                // خبرنگار این گزینه را نمی‌بیند و سمت سرور هم نادیده گرفته می‌شود (NewsFormData)
                ->visible(fn (): bool => self::managesAll()),
            // فقط دبیر به بالا (سمت سرور هم در NewsFormData اجبار می‌شود). تیک روی خبر ذخیره می‌شود و
            // خبر منتشرنشده یا بدون تصویر به‌محض انتشار (دستی، گروهی، زمان‌بندی‌شده) خودکار وارد اسلایدر می‌شود.
            Toggle::make('show_in_slider')
                ->label('نمایش در اسلایدر')
                ->helperText('روشن: خبر بعد از انتشار (و داشتن تصویر اصلی) به انتهای اسلایدر صفحه اصلی اضافه می‌شود. خاموش کردن فقط آن را از اسلایدر خارج می‌کند و حذف نمی‌کند.')
                ->visible(fn (): bool => self::managesAll()),
            // فقط دبیر به بالا (سمت سرور در NewsFormData اجبار می‌شود)؛ خبرهای تیک‌خورده اول بخش «گزیده» صفحه اصلی می‌آیند
            Toggle::make('is_featured')
                ->label('گزیده')
                ->helperText('روشن: خبر در بخش «گزیده» صفحه اصلی نمایش داده می‌شود (جدیدترین اول).')
                ->visible(fn (): bool => self::managesAll()),
            FileUpload::make('featured_image')
                ->label('تصویر اصلی')
                ->live()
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
                ->live(onBlur: true)
                ->maxLength(255)
                ->disabled(fn (Get $get): bool => ! self::canEditFeaturedAlt($get('featured_image'))),
            TextInput::make('featured_alt.en')
                ->label('متن جایگزین تصویر (انگلیسی)')
                ->live(onBlur: true)
                ->maxLength(255)
                ->extraInputAttributes(['dir' => 'ltr'])
                ->disabled(fn (Get $get): bool => ! self::canEditFeaturedAlt($get('featured_image'))),
            DateTimePicker::make('published_at')
                ->label('تاریخ و ساعت انتشار')
                ->jalali()
                ->live()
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
                ->live()
                ->default(fn () => Filament::auth()->id())
                ->visible(fn (): bool => self::managesAll()),
        ];

        return [
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Group::make($fields)->columnSpan(['lg' => 2]),
                Group::make([
                    self::settingsSeoBar('fa'),
                    self::settingsSeoBar('en'),
                ])->columnSpan(['lg' => 1]),
            ]),
        ];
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

    /** اگر هر فیلد انگلیسی پر شده باشد تیتر انگلیسی هم لازم است */
    private static function englishHasContent(Get $get): bool
    {
        foreach (['kicker', 'lead', 'seo_title', 'seo_description', 'slug'] as $field) {
            if (filled($get("{$field}.en"))) {
                return true;
            }
        }

        $body = $get('body.en');

        return is_string($body) && ! NewsFormData::isBlankHtml($body);
    }
}
