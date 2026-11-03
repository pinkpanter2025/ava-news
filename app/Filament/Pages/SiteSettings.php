<?php

namespace App\Filament\Pages;

use App\Models\User;
use App\Services\Media\BrandingStorage;
use App\Services\Media\InvalidImageException;
use App\Services\News\BreakingNewsService;
use App\Services\SettingService;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Components\Attributes\Unexposed;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use UnitEnum;

/**
 * تنظیمات سایت (فقط مدیر کل): عمومی، متن‌های ثابت، شبکه‌های اجتماعی و محتوا.
 * ذخیره با SettingService (نه update گروهی) تا کش پاک شود. فقط کلیدهای فهرست سفید PublicSettings به سایت عمومی می‌رسند.
 *
 * @property-read Schema $form
 */
class SiteSettings extends Page
{
    /** سقف‌های مجاز تنظیمات محتوا */
    public const SLIDER_MIN = 1;

    public const SLIDER_MAX = 20;

    /** هر شبکه اجتماعی ← دامنه‌های مجاز (لینک باید با https و از همین دامنه‌ها باشد) */
    private const SOCIAL_HOSTS = [
        'social_telegram' => ['t.me', 'telegram.me', 'telegram.org'],
        'social_instagram' => ['instagram.com'],
        'social_x' => ['x.com', 'twitter.com'],
        'social_eitaa' => ['eitaa.com'],
    ];

    /** کلیدهای متنی دوزبانه (fa/en) */
    private const LOCALIZED = ['site_name', 'site_tagline', 'footer_text', 'short_intro', 'contact_address'];

    /** کلیدهای متنی ساده */
    private const PLAIN = ['contact_email', 'contact_phone', 'social_telegram', 'social_instagram', 'social_x', 'social_eitaa'];

    /** کلیدهای فایل (مسیر روی دیسک public) */
    private const FILES = ['logo_light', 'logo_dark', 'favicon'];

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

        $state['slider_count'] = $settings->get('slider_count', 5);
        $state['breaking_hours'] = $settings->get('breaking_hours', 6);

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
                    Tab::make('متن‌های ثابت')->schema([
                        Textarea::make('footer_text.fa')->label('متن فوتر (فارسی)')->rows(2)->maxLength(500),
                        Textarea::make('footer_text.en')->label('متن فوتر (انگلیسی)')->rows(2)->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                        Textarea::make('short_intro.fa')->label('معرفی کوتاه (فارسی)')->rows(3)->maxLength(1000),
                        Textarea::make('short_intro.en')->label('معرفی کوتاه (انگلیسی)')->rows(3)->maxLength(1000)->extraInputAttributes(['dir' => 'ltr']),
                        TextInput::make('contact_email')->label('ایمیل تماس')->email()->maxLength(254)->extraInputAttributes(['dir' => 'ltr']),
                        TextInput::make('contact_phone')->label('تلفن تماس')->maxLength(40)->regex('/^[0-9+\-\s()۰-۹]*$/u')->extraInputAttributes(['dir' => 'ltr']),
                        Textarea::make('contact_address.fa')->label('نشانی (فارسی)')->rows(2)->maxLength(500),
                        Textarea::make('contact_address.en')->label('نشانی (انگلیسی)')->rows(2)->maxLength(500)->extraInputAttributes(['dir' => 'ltr']),
                    ]),
                    Tab::make('شبکه‌های اجتماعی')->schema([
                        $this->socialField('social_telegram', 'تلگرام', 'https://t.me/نام_کانال'),
                        $this->socialField('social_instagram', 'اینستاگرام', 'https://instagram.com/نام_صفحه'),
                        $this->socialField('social_x', 'ایکس', 'https://x.com/نام_کاربری'),
                        $this->socialField('social_eitaa', 'ایتا', 'https://eitaa.com/نام_کانال'),
                    ]),
                    Tab::make('محتوا')->schema([
                        TextInput::make('slider_count')
                            ->label('تعداد اسلاید صفحه اصلی')
                            ->required()->numeric()->integer()->minValue(self::SLIDER_MIN)->maxValue(self::SLIDER_MAX),
                        TextInput::make('breaking_hours')
                            ->label('مدت نمایش خبر فوری (ساعت)')
                            ->required()->numeric()->integer()->minValue(BreakingNewsService::MIN_HOURS)->maxValue(BreakingNewsService::MAX_HOURS),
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

        $this->put($settings, 'slider_count', (int) $state['slider_count'], $changed);
        $this->put($settings, 'breaking_hours', (int) $state['breaking_hours'], $changed);

        // مقدار تنظیم‌ها در لاگ نمی‌آید؛ فقط نام کلیدهای تغییرکرده
        activity('settings')
            ->causedBy(Filament::auth()->user())
            ->event('updated')
            ->withProperties(['keys' => $changed])
            ->log('ذخیره تنظیمات سایت');

        Notification::make()->success()->title($changed === [] ? 'تغییری نبود' : 'تنظیمات ذخیره شد')->send();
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

    private function fileField(string $name, string $label, string $help): FileUpload
    {
        return FileUpload::make($name)
            ->label($label)
            ->helperText($help.'. JPG، PNG، WebP تا ۵ مگابایت یا SVG تا ۲۰۰ کیلوبایت (SVG پاک‌سازی می‌شود).')
            ->disk(BrandingStorage::DISK)
            ->visibility('public')
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/svg+xml'])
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

    private function socialField(string $name, string $label, string $placeholder): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->placeholder($placeholder)
            ->maxLength(255)
            ->extraInputAttributes(['dir' => 'ltr'])
            ->rules([fn (): Closure => $this->socialRule($name)]);
    }

    /** لینک شبکه اجتماعی: خالی، یا https از دامنه‌ی همان شبکه (یا زیردامنه‌اش) */
    private function socialRule(string $name): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($name): void {
            if ($value === null || trim((string) $value) === '') {
                return;
            }

            $parts = parse_url(trim((string) $value));
            $host = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
            $allowed = false;

            foreach (self::SOCIAL_HOSTS[$name] as $domain) {
                $allowed = $allowed || $host === $domain || str_ends_with($host, '.'.$domain);
            }

            if ($scheme !== 'https' || ! $allowed || isset($parts['user']) || isset($parts['pass'])) {
                $fail('لینک باید با https و از دامنه‌ی '.implode(' یا ', self::SOCIAL_HOSTS[$name]).' باشد.');
            }
        };
    }
}
