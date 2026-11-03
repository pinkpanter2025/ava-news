<?php

namespace App\Filament\Pages;

use App\Jobs\RestoreDatabaseJob;
use App\Jobs\RunBackupJob;
use App\Models\User;
use App\Services\Backup\BackupCatalog;
use App\Services\Backup\RestoreService;
use App\Services\System\StorageReport;
use App\Support\PersianFormat;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use UnitEnum;

/**
 * پشتیبان‌گیری و بازگردانی (فقط مدیر کل).
 * پشتیبان روزانه ۰۳:۰۰ خودکار است؛ «پشتیبان‌گیری همین حالا» و «بازگردانی» هر دو در صف اجرا می‌شوند (به worker صف نیاز است).
 * بازگردانی فقط دیتابیس را برمی‌گرداند و با تایپ کلمه‌ی «بازگردانی» تأیید می‌شود.
 */
class BackupManagement extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static string|UnitEnum|null $navigationGroup = 'سیستم';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'پشتیبان‌گیری';

    protected static ?string $title = 'پشتیبان‌گیری و بازگردانی';

    protected static ?string $slug = 'backups';

    protected string $view = 'filament.admin.pages.backup-management';

    /** نام پشتیبانی که کاربر برای بازگردانی انتخاب کرده (هنوز اجرا نشده) */
    public string $restoreTarget = '';

    /** کلمه‌ی تأییدی که کاربر تایپ می‌کند */
    public string $confirmWord = '';

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->hasRole('super_admin') && $user->can('system.manage');
    }

    /** @return list<array{name: string, size: string, date: string}> */
    public function backups(): array
    {
        return array_map(fn (array $backup): array => [
            'name' => $backup['name'],
            'size' => StorageReport::humanSize($backup['size']),
            'date' => PersianFormat::dateTime($backup['created_at']),
        ], app(BackupCatalog::class)->all());
    }

    public function backupNow(): void
    {
        abort_unless(self::canAccess(), 403);

        RunBackupJob::dispatch($this->currentUserId());

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_requested')->log('درخواست پشتیبان‌گیری دستی');

        Notification::make()->success()->title('پشتیبان‌گیری در صف قرار گرفت')->body('چند دقیقه‌ی دیگر در فهرست دیده می‌شود.')->send();
    }

    public function download(string $name): ?StreamedResponse
    {
        abort_unless(self::canAccess(), 403);

        $catalog = app(BackupCatalog::class);

        if (! $catalog->exists($name)) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return null;
        }

        activity('backups')->causedBy(Filament::auth()->user())->event('backup_downloaded')->withProperties(['backup' => $name])->log('دانلود پشتیبان');

        return Storage::disk(BackupCatalog::DISK)->download($catalog->diskPath($name), $name);
    }

    public function startRestore(string $name): void
    {
        abort_unless(self::canAccess(), 403);

        if (! app(BackupCatalog::class)->exists($name)) {
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return;
        }

        $this->restoreTarget = $name;
        $this->confirmWord = '';
    }

    public function cancelRestore(): void
    {
        $this->restoreTarget = '';
        $this->confirmWord = '';
    }

    public function confirmRestore(): void
    {
        abort_unless(self::canAccess(), 403);

        if (! RestoreService::isConfirmed($this->confirmWord)) {
            Notification::make()->danger()->title('کلمه‌ی تأیید درست نیست')->body('باید دقیقاً «'.RestoreService::CONFIRM_WORD.'» را تایپ کنید.')->send();

            return;
        }

        // نام دوباره با فهرست واقعی سنجیده می‌شود؛ مقدار Livewire از مرورگر قابل دستکاری است
        if (! app(BackupCatalog::class)->exists($this->restoreTarget)) {
            $this->cancelRestore();
            Notification::make()->danger()->title('این پشتیبان پیدا نشد')->send();

            return;
        }

        $name = $this->restoreTarget;

        activity('backups')->causedBy(Filament::auth()->user())->event('restore_requested')->withProperties(['backup' => $name])->log('درخواست بازگردانی دیتابیس');

        RestoreDatabaseJob::dispatch($name, $this->currentUserId());

        $this->cancelRestore();

        Notification::make()->warning()->title('بازگردانی در صف قرار گرفت')
            ->body('اول یک پشتیبان ایمنی ساخته می‌شود. بعد از پایان، ممکن است لازم باشد دوباره وارد پنل شوید.')->send();
    }

    private function currentUserId(): ?int
    {
        $user = Filament::auth()->user();

        return $user instanceof User ? $user->id : null;
    }
}
