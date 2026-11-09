<?php

namespace App\Filament\Pages\Auth;

use App\Models\Media;
use App\Models\User;
use App\Services\Auth\AdminSessions;
use App\Services\Media\ImageProcessor;
use App\Services\Media\InvalidImageException;
use App\Services\Users\UserService;
use App\Support\PersianFormat;
use App\Support\Security\StaffPasswordPolicy;
use Filament\Auth\Pages\EditProfile;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use SensitiveParameter;

/**
 * «پروفایل من» برای همه‌ی کاربران پنل: نام، نام کاربری، آواتار و تغییر رمز با رمز فعلی (حداقل ۱۲ نویسه).
 *
 * ایمیل فقط نمایش داده می‌شود: تغییر ایمیل نیاز به تأیید با ایمیل واقعی دارد که فعلاً نیست.
 * ورود دومرحله‌ای: بخش مدیریت آن را خود Filament فقط وقتی نشان می‌دهد که ADMIN_2FA_REQUIRED روشن باشد
 * (در حالت خاموش هیچ روش دومرحله‌ای ثبت نیست).
 */
class MyProfile extends EditProfile
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            $this->getLastLoginComponent(),
            $this->getNameFormComponent(),
            $this->getUsernameFormComponent(),
            $this->getAvatarFormComponent(),
            $this->getEmailFormComponent(),
            $this->getPasswordFormComponent(),
            $this->getPasswordConfirmationFormComponent(),
            $this->getCurrentPasswordFormComponent(),
        ]);
    }

    /** «آخرین ورود» پیش از ورود فعلی با زمان و IP؛ اگر کاربر آن را نمی‌شناسد باید رمز را عوض کند */
    protected function getLastLoginComponent(): Component
    {
        return Text::make(function (): string {
            $user = Filament::auth()->user();
            if (! $user instanceof User || $user->previous_login_at === null) {
                return 'آخرین ورود قبلی: ثبت نشده (این اولین ورود ثبت‌شده است).';
            }

            return 'آخرین ورود قبلی: '.PersianFormat::dateTime($user->previous_login_at).' از IP '.($user->previous_login_ip ?? 'نامعلوم')
                .'. اگر این ورود کار شما نبوده، همین حالا رمز را عوض کنید؛ همه‌ی نشست‌های دیگر بسته می‌شوند.';
        });
    }

    protected function getUsernameFormComponent(): Component
    {
        return TextInput::make('username')
            ->label('نام کاربری')
            ->helperText('اختیاری؛ حروف انگلیسی، عدد، نقطه و زیرخط (۳ تا ۳۰ نویسه). با آن هم می‌شود وارد شد.')
            ->maxLength(30)
            ->rules(fn (): array => ['nullable', ...array_values(array_filter(
                User::usernameRules((int) Filament::auth()->id()),
                fn (mixed $rule): bool => $rule !== 'required',
            ))])
            ->extraInputAttributes(['dir' => 'ltr']);
    }

    protected function getAvatarFormComponent(): Component
    {
        return FileUpload::make('avatar')
            ->label('تصویر پروفایل')
            ->helperText('JPG، PNG یا WebP تا ۵ مگابایت')
            ->avatar()
            ->disk(ImageProcessor::DISK)
            ->visibility('public')
            ->acceptedFileTypes(ImageProcessor::ALLOWED_MIMES)
            ->maxSize((int) (ImageProcessor::MAX_BYTES / 1024))
            // مسیر از مرورگر می‌آید؛ فقط مسیری که رسانه‌ی ساخته‌شده توسط خودمان باشد پذیرفته می‌شود
            ->preventFilePathTampering(true, fn (string $file): bool => Media::query()
                ->where('disk', ImageProcessor::DISK)->where('path', $file)->exists())
            ->saveUploadedFileUsing(function (TemporaryUploadedFile $file): string {
                try {
                    $media = app(ImageProcessor::class)->process((string) $file->getRealPath(), (int) Filament::auth()->id());

                    return $media->path;
                } catch (InvalidImageException $exception) {
                    throw ValidationException::withMessages(['data.avatar' => $exception->getMessage()]);
                }
            })
            // فایل‌های آپلودشده هرگز از storage پاک نمی‌شوند؛ حذف از فرم فقط اتصال را برمی‌دارد
            ->deleteUploadedFileUsing(fn () => null);
    }

    /** ایمیل فقط نمایش است و ذخیره نمی‌شود */
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('ایمیل')
            ->helperText('تغییر ایمیل فعلاً ممکن نیست؛ از مدیر کل بخواهید.')
            ->disabled()
            ->dehydrated(false)
            ->extraInputAttributes(['dir' => 'ltr']);
    }

    protected function getPasswordFormComponent(): Component
    {
        return TextInput::make('password')
            ->label('رمز تازه')
            ->helperText('حداقل '.UserService::MIN_PASSWORD_LENGTH.' نویسه، ترکیبی از حرف و عدد و غیرقابل حدس؛ خالی بگذارید تا رمز عوض نشود. با تغییر رمز، همه‌ی نشست‌های دیگر شما بسته می‌شوند.')
            ->validationAttribute('رمز تازه')
            ->password()
            ->revealable()
            ->rules(StaffPasswordPolicy::rules())
            ->maxLength(200)
            ->showAllValidationMessages()
            ->autocomplete('new-password')
            ->dehydrated(fn (#[SensitiveParameter] $state): bool => filled($state))
            ->dehydrateStateUsing(fn (#[SensitiveParameter] $state): string => Hash::make($state))
            ->live(debounce: 500)
            ->same('passwordConfirmation');
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(#[SensitiveParameter] array $data): array
    {
        if (array_key_exists('username', $data)) {
            // خالی یعنی بدون نام کاربری (ستون nullable است)
            $data['username'] = is_string($data['username']) && trim($data['username']) !== '' ? User::normalizeUsername($data['username']) : null;
        }

        return $data;
    }

    /**
     * فقط فیلدهای مجاز ذخیره می‌شود (نام، نام کاربری، آواتار، رمز)؛ هر کلید دیگر از داده‌ی Livewire نادیده گرفته می‌شود.
     * با تغییر رمز، پرچم «رمز موقت» برداشته می‌شود و رویداد (بدون مقدار رمز) در لاگ فعالیت می‌آید.
     */
    protected function handleRecordUpdate(Model $record, #[SensitiveParameter] array $data): Model
    {
        abort_unless($record instanceof User, 403);

        $changes = array_intersect_key($data, array_flip(['name', 'username', 'avatar', 'password']));
        $passwordChanged = array_key_exists('password', $changes);

        $record->fill(array_diff_key($changes, ['password' => true]));
        if ($passwordChanged) {
            $record->password = (string) $changes['password']; // قبلاً hash شده؛ cast hashed دوباره hash نمی‌کند
            $record->must_change_password = false;
        }
        $record->save();

        if ($passwordChanged) {
            // همه‌ی نشست‌های دیگر این کاربر بسته می‌شوند؛ نشست همین مرورگر می‌ماند
            app(AdminSessions::class)->revoke($record, keepCurrent: true);
        }

        activity('users')
            ->performedOn($record)
            ->causedBy($record)
            ->event($passwordChanged ? 'password_changed' : 'profile_updated')
            ->withProperties(['fields' => array_keys(array_diff_key($changes, ['password' => true]))])
            ->log($passwordChanged ? 'تغییر رمز توسط خود کاربر' : 'ویرایش پروفایل توسط خود کاربر');

        return $record;
    }
}
