<?php

namespace App\Filament\Pages;

use App\Console\Commands\PrunePageVisitsCommand;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Auth\AdminSecurity;
use App\Services\Media\BrandingStorage;
use App\Services\Media\ImageWatermarker;
use App\Services\Media\InvalidImageException;
use App\Services\News\BreakingNewsService;
use App\Services\Newsletter\DailyDigest;
use App\Services\Prices\EffectivePrice;
use App\Services\Rss\RssFeedFetcher;
use App\Services\SettingService;
use App\Services\Social\SocialLinkService;
use App\Support\SocialIcons;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * تنظیمات سایت (فقط مدیر کل): عمومی، اطلاعات تماس و فوتر، شبکه‌های اجتماعی و محتوا.
 * ذخیره با SettingService (نه update گروهی) تا کش پاک شود. فقط کلیدهای فهرست سفید PublicSettings به سایت عمومی می‌رسند.
 *
 * @property-read Schema $form
 */
class SiteSettings extends Page
{
    /** سقف‌های مجاز تنظیمات محتوا */
    public const SLIDER_MIN = 1;

    public const SLIDER_MAX = 20;

    /** کلیدهای متنی دوزبانه (fa/en) */
    private const LOCALIZED = ['site_name', 'site_tagline', 'footer_text', 'short_intro', 'contact_address'];

    /** کلیدهای متنی ساده */
    private const PLAIN = ['contact_email', 'contact_phone'];

    /** کلیدهای فایل (مسیر روی دیسک public) */
    private const FILES = ['logo_light', 'logo_dark', 'favicon', ImageWatermarker::IMAGE_KEY];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'تنظیمات سایت';

    protected static ?string $title = 'تنظیمات سایت';

    protected static ?string $slug = 'site-settings';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** فقط مدیر کل (نقش و دسترسی settings.update)؛ بررسی روی کلاس صفحه تا آدرس مستقیم هم ۴۰۳ بدهد */
    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin') && $user->can('settings.update');
    }

    public function mount(): void
    {
        $settings = app(SettingService::class);
        $state = [];

        foreach (self::LOCALIZED as $key) {
            $value = $settings->get($key);
            $state[$key] = ['fa' => is_array($value) ? (string) ($value['fa'] ?? '') : '', 'en' => is_array($value) ? (string) ($value['en'] ?? '') : ''];
        }
        foreach ([...self::PLAIN, ...self::FILES] as $key) {
            $value = $settings->get($key);
            $state[$key] = is_string($value) ? $value : '';
        }

        $state['social_links'] = app(SocialLinkService::class)->forForm();
        $state['slider_count'] = $settings->get('slider_count', 5);
        $state['breaking_hours'] = $settings->get('breaking_hours', 6);
        $state['visit_retention_days'] = $settings->get('visit_retention_days', PrunePageVisitsCommand::DEFAULT_DAYS);
        $state['newsletter_digest_hour'] = $settings->get(DailyDigest::HOUR_KEY, DailyDigest::DEFAULT_HOUR);
        $state['rss_title_similarity'] = $settings->get('rss_title_similarity', RssFeedFetcher::DEFAULT_SIMILARITY);
        $state[EffectivePrice::STALE_KEY] = $settings->get(EffectivePrice::STALE_KEY, EffectivePrice::DEFAULT_STALE_MINUTES);
        $security = app(AdminSecurity::class);
        $state[AdminSecurity::IDLE_KEY] = $security->idleMinutes();
        $state[AdminSecurity::ATTEMPTS_KEY] = $security->maxAttempts();
        $state[AdminSecurity::LOCK_KEY] = $security->lockMinutes();
        $state[ImageWatermarker::ENABLED_KEY] = (bool) $settings->get(ImageWatermarker::ENABLED_KEY, false);
        $state[ImageWatermarker::POSITION_KEY] = $settings->get(ImageWatermarker::POSITION_KEY, ImageWatermarker::DEFAULT_POSITION);
        $state[ImageWatermarker::OPACITY_KEY] = $settings->get(ImageWatermarker::OPACITY_KEY, ImageWatermarker::DEFAULT_OPACITY);
        $state[ImageWatermarker::SCALE_KEY] = $settings->get(ImageWatermarker::SCALE_KEY, ImageWatermarker::DEFAULT_SCALE);

        $this->form->fill($state);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make('site-settings')->persistTabInQueryString()->tabs([
                    Tab::make('عمومی')->schema([
                        TextInput::make('site_name.fa')->label('نام سایت (فارسی)')->required()->maxLength(100),
                        TextInput::make('site_name.en')->label('نام سایت (انگلیسی)')->required()->maxLength(100)->extraInputAttributes(['dir' => 'ltr']),
                        TextInput::make('site_tagline.fa')->label('شعار (فارسی)')->maxLength(200),
                        TextInput::make('site_tagline.en')->label('شعار (انگلیسی)')->maxLength(200)->extraInputAttributes(['dir' => 'ltr']),
                        $this->fileField('logo_light', 'لوگوی روشن', 'برای پس‌زمینه‌ی روشن'),
                        $this->fileField('logo_dark', 'لوگوی تیره', 'برای پس‌زمینه‌ی تیره'),
                        $this->fileField('favicon', 'Favicon', 'تصویر مربع‌شکل؛ SVG هم مجاز است'),
                    ]),
                    Tab::make('اطلاعات تماس و فوتر')->schema([
                        Textarea::make('footer_text.fa')->label('متن فوتر (فارسی)')->helperText('پایین فوتر، کنار حق نشر.')->rows(2)->maxLength(500),
                        Textarea::make('footer_text.en')->label('متن فوتر (انگلیسی)')->rows(2)->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                        Textarea::make('short_intro.fa')->label('معرفی کوتاه (فارسی)')->helperText('ستون «معرفی» فوتر و توضیح صفحه اصلی در گوگل.')->rows(3)->maxLength(1000),
                        Textarea::make('short_intro.en')->label('معرفی کوتاه (انگلیسی)')->rows(3)->maxLength(1000)->extraInputAttributes(['dir' => 'ltr']),
                        TextInput::make('contact_email')->label('ایمیل تماس')->helperText('ستون «تماس با ما» فوتر و صفحه تماس.')->email()->maxLength(254)->extraInputAttributes(['dir' => 'ltr']),
                        TextInput::make('contact_phone')->label('تلفن تماس')->maxLength(40)->regex('/^[0-9+\-\s()۰-۹]*$/u')->extraInputAttributes(['dir' => 'ltr']),
                        Textarea::make('contact_address.fa')->label('نشانی (فارسی)')->rows(2)->maxLength(500),
                        Textarea::make('contact_address.en')->label('نشانی (انگلیسی)')->rows(2)->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                    ]),
                    Tab::make('شبکه‌های اجتماعی')->schema([
                        $this->socialLinksField(),
                    ]),
                    Tab::make('تصاویر و واترمارک')->schema([
                        Toggle::make(ImageWatermarker::ENABLED_KEY)
                            ->label('واترمارک لوگو روی تصاویر')
                            ->helperText('فقط روی نسخه‌های جدیدِ تصویر (۶۴۰ پیکسل به بالا) گذاشته می‌شود، نه روی اصل تصویر. تصاویر قبلی را با دستور ava:regenerate-images دوباره بسازید.')
                            ->live(),
                        Select::make(ImageWatermarker::POSITION_KEY)->label('جایگاه')->options(ImageWatermarker::POSITIONS)->required()->native(false),
                        TextInput::make(ImageWatermarker::OPACITY_KEY)->label('شفافیت (درصد)')->helperText('۱۰۰ یعنی کاملاً پررنگ.')->required()->numeric()->integer()->minValue(5)->maxValue(100),
                        TextInput::make(ImageWatermarker::SCALE_KEY)->label('اندازه‌ی لوگو (درصد عرض تصویر)')->required()->numeric()->integer()->minValue(5)->maxValue(60),
                        $this->fileField(ImageWatermarker::IMAGE_KEY, 'لوگوی واترمارک (اختیاری)', 'اگر خالی بماند «لوگوی روشن» استفاده می‌شود؛ لوگوی SVG برای واترمارک پشتیبانی نمی‌شود، پس برای SVG یک PNG شفاف اینجا بگذارید', allowSvg: false),
                    ]),
                    Tab::make('امنیت ورود')->schema([
                        TextInput::make(AdminSecurity::IDLE_KEY)
                            ->label('خروج خودکار پنل بعد از بی‌کاری (دقیقه)')
                            ->helperText('تایپ، کلیک، حرکت موس و اسکرول فعالیت حساب می‌شود؛ کاربر فعال هرگز خارج نمی‌شود. ۲ دقیقه پیش از خروج هشدار داده می‌شود.')
                            ->required()->numeric()->integer()->minValue(AdminSecurity::IDLE_RANGE[0])->maxValue(AdminSecurity::IDLE_RANGE[1]),
                        TextInput::make(AdminSecurity::ATTEMPTS_KEY)
                            ->label('تعداد تلاش ناموفق تا قفل موقت')
                            ->helperText('برای هر حساب و هر IP جدا شمرده می‌شود.')
                            ->required()->numeric()->integer()->minValue(AdminSecurity::ATTEMPTS_RANGE[0])->maxValue(AdminSecurity::ATTEMPTS_RANGE[1]),
                        TextInput::make(AdminSecurity::LOCK_KEY)
                            ->label('مدت قفل موقت (دقیقه)')
                            ->helperText('هر قفل بعدی در ۲۴ ساعت دو برابر قبلی است (مثلاً ۱۵، ۳۰، ۶۰).')
                            ->required()->numeric()->integer()->minValue(AdminSecurity::LOCK_RANGE[0])->maxValue(AdminSecurity::LOCK_RANGE[1]),
                    ]),
                    Tab::make('محتوا')->schema([
                        TextInput::make('slider_count')
                            ->label('تعداد اسلاید صفحه اصلی')
                            ->required()->numeric()->integer()->minValue(self::SLIDER_MIN)->maxValue(self::SLIDER_MAX),
                        TextInput::make('breaking_hours')
                            ->label('مدت نمایش خبر فوری (ساعت)')
                            ->required()->numeric()->integer()->minValue(BreakingNewsService::MIN_HOURS)->maxValue(BreakingNewsService::MAX_HOURS),
                        TextInput::make('visit_retention_days')
                            ->label('مدت نگهداری بازدیدهای خام (روز)')
                            ->helperText('بازدیدهای قدیمی‌تر هر شب پاک می‌شوند؛ آمار روزانه و شمارنده‌ی بازدید خبر می‌ماند.')
                            ->required()->numeric()->integer()->minValue(PrunePageVisitsCommand::MIN_DAYS)->maxValue(PrunePageVisitsCommand::MAX_DAYS),
                        TextInput::make('newsletter_digest_hour')
                            ->label('ساعت ارسال خلاصه‌ی روزانه‌ی خبرنامه (۰ تا ۲۳)')
                            ->helperText('هر روز در این ساعت، خبرهای منتشرشده‌ی همان روز برای مشترکین فرستاده می‌شود (فقط وقتی سرویس ایمیل روشن است).')
                            ->required()->numeric()->integer()->minValue(0)->maxValue(23),
                        TextInput::make(EffectivePrice::STALE_KEY)
                            ->label('مدت تازگی قیمت خودکار (دقیقه)')
                            ->helperText('اگر قیمت خودکار یک قلم قدیمی‌تر از این مدت باشد یا منبعش خطا بدهد، قیمت دستی نشان داده می‌شود.')
                            ->required()->numeric()->integer()->minValue(EffectivePrice::MIN_STALE_MINUTES)->maxValue(EffectivePrice::MAX_STALE_MINUTES),
                        TextInput::make('rss_title_similarity')
                            ->label('آستانه‌ی شباهت تیتر خبرهای RSS (درصد)')
                            ->helperText('تیتر خبر تازه اگر به این اندازه (یا بیشتر) شبیه یک خبر اخیر باشد، تکراری حساب و ذخیره نمی‌شود.')
                            ->required()->numeric()->integer()->minValue(50)->maxValue(100),
                    ]),
                ]),
            ])
            ->statePath('data');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([$this->formContent()]);
    }

    #[Unexposed]
    public function formContent(): Component
    {
        return Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler('save')
            ->footer([
                Actions::make([
                    Action::make('save')->label('ذخیره')->submit('save')->keyBindings(['mod+s']),
                ])->key('form-actions'),
            ]);
    }

    public function save(): void
    {
        abort_unless(self::canAccess(), 403);

        /** @var array<string, mixed> $state */
        $state = $this->form->getState();
        $settings = app(SettingService::class);
        $changed = [];

        foreach (self::LOCALIZED as $key) {
            $value = ['fa' => trim((string) data_get($state, "{$key}.fa", '')), 'en' => trim((string) data_get($state, "{$key}.en", ''))];
            $this->put($settings, $key, $value, $changed);
        }

        foreach (self::PLAIN as $key) {
            $this->put($settings, $key, trim((string) ($state[$key] ?? '')), $changed);
        }

        foreach (self::FILES as $key) {
            $value = $state[$key] ?? '';
            $path = is_array($value) ? (string) (end($value) ?: '') : (string) $value;
            $this->put($settings, $key, $path, $changed);
        }

        $this->saveSocialLinks($state, $changed);

        $this->put($settings, 'slider_count', (int) $state['slider_count'], $changed);
        $this->put($settings, 'breaking_hours', (int) $state['breaking_hours'], $changed);
        $this->put($settings, 'visit_retention_days', (int) $state['visit_retention_days'], $changed);
        $this->put($settings, DailyDigest::HOUR_KEY, (int) $state['newsletter_digest_hour'], $changed);
        $this->put($settings, 'rss_title_similarity', (int) $state['rss_title_similarity'], $changed);
        $this->put($settings, EffectivePrice::STALE_KEY, (int) $state[EffectivePrice::STALE_KEY], $changed);
        foreach ([AdminSecurity::IDLE_KEY, AdminSecurity::ATTEMPTS_KEY, AdminSecurity::LOCK_KEY] as $key) {
            $this->put($settings, $key, (int) $state[$key], $changed);
        }
        $this->put($settings, ImageWatermarker::ENABLED_KEY, (bool) ($state[ImageWatermarker::ENABLED_KEY] ?? false), $changed);
        $this->put($settings, ImageWatermarker::POSITION_KEY, array_key_exists((string) ($state[ImageWatermarker::POSITION_KEY] ?? ''), ImageWatermarker::POSITIONS) ? $state[ImageWatermarker::POSITION_KEY] : ImageWatermarker::DEFAULT_POSITION, $changed);
        $this->put($settings, ImageWatermarker::OPACITY_KEY, (int) $state[ImageWatermarker::OPACITY_KEY], $changed);
        $this->put($settings, ImageWatermarker::SCALE_KEY, (int) $state[ImageWatermarker::SCALE_KEY], $changed);

        // مقدار تنظیم‌ها در لاگ نمی‌آید؛ فقط نام کلیدهای تغییرکرده
        activity('settings')
            ->causedBy(Filament::auth()->user())
            ->event('updated')
            ->withProperties(['keys' => $changed])
            ->log('ذخیره تنظیمات سایت');

        Notification::make()->success()->title($changed === [] ? 'تغییری نبود' : 'تنظیمات ذخیره شد')->send();
    }

    /**
     * شبکه‌های اجتماعی در جدول خودشان ذخیره می‌شوند (نه کلید تنظیمات).
     *
     * @param  array<string, mixed>  $state
     * @param  list<string>  $changed
     */
    private function saveSocialLinks(array $state, array &$changed): void
    {
        $rows = array_values(array_filter((array) ($state['social_links'] ?? []), 'is_array'));
        $rows = array_map(function (array $row): array {
            // فایل آپلودی ممکن است آرایه‌ی تک‌عضوی باشد (حالت FileUpload)
            $icon = $row['custom_icon'] ?? '';
            $row['custom_icon'] = is_array($icon) ? (string) (end($icon) ?: '') : (string) $icon;

            return $row;
        }, $rows);

        try {
            $result = app(SocialLinkService::class)->sync($rows, Filament::auth()->user() instanceof User ? Filament::auth()->user() : null);
        } catch (AdminActionException $exception) {
            throw ValidationException::withMessages(['data.social_links' => $exception->getMessage()]);
        }

        if (array_sum($result) > 0) {
            $changed[] = 'social_links';
        }
    }

    /**
     * فقط مقدار تغییرکرده نوشته می‌شود (هر کلید جدا با SettingService → کش پاک می‌شود).
     *
     * @param  list<string>  $changed
     */
    private function put(SettingService $settings, string $key, mixed $value, array &$changed): void
    {
        $current = $settings->get($key);

        // ستون JSON در MySQL ترتیب کلیدها را عوض می‌کند (en قبل از fa)؛ برای آرایه‌ها ترتیب مهم نیست
        if ($current === $value || (is_array($current) && is_array($value) && $current == $value)) {
            return;
        }

        $settings->set($key, $value);
        $changed[] = $key;
    }

    private function fileField(string $name, string $label, string $help, bool $allowSvg = true): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->helperText($help.($allowSvg ? '. JPG، PNG، WebP تا ۵ مگابایت یا SVG تا ۲۰۰ کیلوبایت (SVG پاک‌سازی می‌شود).' : '. PNG شفاف، WebP یا JPG تا ۵ مگابایت.'))
            ->disk(BrandingStorage::DISK)
            ->visibility('public')
            ->acceptedFileTypes($allowSvg ? ['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'] : ['image/jpeg', 'image/png', 'image/webp'])
            ->maxSize(5120)
            // مسیر از مرورگر می‌آید؛ فقط فایلی که خودمان ساخته‌ایم پذیرفته می‌شود
            ->preventFilePathTampering(true, fn (string $file): bool => app(BrandingStorage::class)->isKnownPath($file))
            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file) use ($name): string {
                try {
                    return app(BrandingStorage::class)->store((string) $file->getRealPath(), (int) Filament::auth()->id());
                } catch (InvalidImageException $exception) {
                    throw ValidationException::withMessages(["data.{$name}" => $exception->getMessage()]);
                }
            })
            // فایل‌های آپلودشده هرگز از storage پاک نمی‌شوند؛ حذف از فرم فقط اتصال را برمی‌دارد
            ->deleteUploadedFileUsing(fn () => null);
    }

    /**
     * فهرست پویای شبکه‌های اجتماعی: افزودن، حذف، مرتب‌سازی با کشیدن، فعال/غیرفعال.
     * آدرس فقط https؛ آیکون یا از فهرست آماده است یا SVG آپلودی که پاک‌سازی می‌شود.
     */
    private function socialLinksField(): Repeater
    {
        return Repeater::make('social_links')
            ->label('شبکه‌های اجتماعی')
            ->addActionLabel('افزودن شبکه')
            ->reorderable()
            ->reorderableWithButtons()
            ->deletable()
            ->maxItems(SocialLinkService::MAX_LINKS)
            ->itemLabel(fn (array $state): ?string => filled($state['name'] ?? null) ? (string) $state['name'] : null)
            ->collapsible()
            ->schema([
                Hidden::make('id'),
                TextInput::make('name')->label('نام')->required()->maxLength(SocialLinkService::MAX_NAME_LENGTH),
                TextInput::make('url')
                    ->label('آدرس (فقط https)')
                    ->helperText('اختیاری. خالی باشد، آیکون در فوتر کم‌رنگ و غیرقابل کلیک دیده می‌شود؛ با وارد کردن آدرس خودکار فعال می‌شود.')
                    ->maxLength(255)
                    ->placeholder('https://t.me/نام_کانال')
                    ->extraInputAttributes(['dir' => 'ltr'])
                    ->rules([fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                        if (! SocialLinkService::isBlank((string) $value) && ($error = SocialLinkService::urlError((string) $value)) !== null) {
                            $fail($error);
                        }
                    }]),
                Select::make('icon')->label('آیکون')->options(SocialIcons::options())->required()->native(false)->live(),
                $this->fileField('custom_icon', 'فایل SVG آیکون', 'فقط SVG')
                    ->acceptedFileTypes(['image/svg+xml'])
                    ->visible(fn (Get $get): bool => $get('icon') === SocialIcons::CUSTOM)
                    ->required(fn (Get $get): bool => $get('icon') === SocialIcons::CUSTOM),
                Toggle::make('is_active')->label('فعال')->default(true),
            ]);
    }
}
