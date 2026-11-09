<?php

namespace App\Filament\Concerns;

use App\Models\User;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Spatie\Activitylog\Models\Activity;

/**
 * قفل همزمانی ویرایش (optimistic locking) برای صفحه‌های ویرایش پنل (خبر، صفحه‌ی ثابت).
 *
 * - هنگام باز شدن فرم، زمان آخرین ذخیره‌ی رکورد نگه داشته می‌شود (Locked: مرورگر نمی‌تواند عوضش کند).
 * - هنگام ذخیره، اگر کس دیگری در این فاصله رکورد را ذخیره، منتشر یا رد کرده باشد، ذخیره انجام نمی‌شود؛
 *   فرم با همه‌ی تغییرات کاربر دست‌نخورده می‌ماند و هشدار با نام و زمان آن ویرایش و دو گزینه نمایش داده می‌شود:
 *   «ذخیره و جایگزینی» یا «باز کردن نسخه‌ی تازه در تب جدید» (برای مقایسه و کپی).
 * - حضور: اگر هنگام باز کردن فرم کسی دیگر همین رکورد را در چند دقیقه‌ی اخیر باز کرده باشد، از همان ابتدا هشدار داده می‌شود.
 */
trait GuardsConcurrentEdits
{
    /** نسخه‌ی رکورد هنگام باز شدن فرم (یا آخرین ذخیره‌ی خود کاربر) */
    #[Locked]
    public ?string $loadedVersion = null;

    /** کاربر پس از دیدن هشدار، جایگزینی آگاهانه را تأیید کرده است */
    #[Locked]
    public bool $overwriteConfirmed = false;

    /** مدت اعتبار «در حال ویرایش» (ثانیه)؛ با هر درخواست صفحه تمدید می‌شود */
    private static int $presenceSeconds = 360;

    /** صفحه‌ی ویرایش بعد از parent::mount() صدا می‌زند (رکورد آن موقع آماده است) */
    protected function initConcurrentEditGuard(): void
    {
        $this->loadedVersion = $this->versionOf($this->getRecord());
        $this->warnAboutOtherEditors();
        $this->touchPresence();
    }

    public function hydrateGuardsConcurrentEdits(): void
    {
        $this->touchPresence();
    }

    /** پیش از ذخیره (Filament hook): اگر نسخه عوض شده، ذخیره متوقف و هشدار داده می‌شود */
    protected function beforeSave(): void
    {
        $record = $this->getRecord();
        $current = $this->versionOf($record->newQuery()->whereKey($record->getKey())->first() ?? $record);

        if ($this->overwriteConfirmed || $current === $this->loadedVersion) {
            return;
        }

        Notification::make()
            ->warning()
            ->title('این مطلب در این فاصله تغییر کرده است')
            ->body($this->lastChangeDescription($record).' تغییرات شما ذخیره نشد ولی در فرم سر جایش است. می‌توانید نسخه‌ی تازه را در تب جدید ببینید، یا تغییرات خودتان را جایگزین کنید.')
            ->persistent()
            ->actions([
                Action::make('overwrite')
                    ->label('ذخیره و جایگزینی')
                    ->button()
                    ->color('danger')
                    ->dispatch('ava-overwrite-confirmed'),
                Action::make('openFresh')
                    ->label('نسخه‌ی تازه در تب جدید')
                    ->url(static::getResource()::getUrl('edit', ['record' => $record]), shouldOpenInNewTab: true),
            ])
            ->send();

        $this->halt();
    }

    /** بعد از ذخیره‌ی موفق (از afterSave صفحه)، نسخه‌ی تازه مبنای ذخیره‌ی بعدی است */
    protected function refreshConcurrentEditGuard(): void
    {
        $this->loadedVersion = $this->versionOf($this->getRecord()->refresh());
        $this->overwriteConfirmed = false;
    }

    /** دکمه‌ی «ذخیره و جایگزینی» در هشدار */
    #[On('ava-overwrite-confirmed')]
    public function overwriteAndSave(): void
    {
        $this->overwriteConfirmed = true;
        $this->save();
    }

    private function versionOf(Model $record): ?string
    {
        $updatedAt = $record->getAttribute('updated_at');

        return $updatedAt === null ? null : (string) $updatedAt->getTimestamp();
    }

    private function presenceKey(): string
    {
        $record = $this->getRecord();

        return 'ava:editing:'.$record->getMorphClass().':'.$record->getKey();
    }

    /** @return array<int, int> شناسه‌ی کاربر ← زمان آخرین حضور */
    private function presence(): array
    {
        $now = now()->getTimestamp();

        return array_filter((array) Cache::get($this->presenceKey(), []), fn (mixed $at): bool => is_int($at) && $now - $at < self::$presenceSeconds);
    }

    private function touchPresence(): void
    {
        $userId = Filament::auth()->id();
        if ($userId === null) {
            return;
        }

        $presence = $this->presence();
        $presence[(int) $userId] = now()->getTimestamp();
        Cache::put($this->presenceKey(), $presence, self::$presenceSeconds);
    }

    private function warnAboutOtherEditors(): void
    {
        $others = array_diff_key($this->presence(), [(int) Filament::auth()->id() => true]);
        if ($others === []) {
            return;
        }

        $names = User::query()->whereKey(array_keys($others))->pluck('name')->implode('، ');
        Notification::make()
            ->warning()
            ->title('کس دیگری هم این مطلب را باز کرده است')
            ->body("{$names} در چند دقیقه‌ی اخیر همین مطلب را برای ویرایش باز کرده است. اگر هر دو ذخیره کنید، دومی پیش از جایگزینی هشدار می‌گیرد.")
            ->persistent()
            ->send();
    }

    private function lastChangeDescription(Model $record): string
    {
        $activity = Activity::query()
            ->where('subject_type', $record->getMorphClass())
            ->where('subject_id', $record->getKey())
            ->latest('id')
            ->first();
        $causer = $activity?->causer;
        $who = $causer instanceof User ? $causer->name : 'کاربر دیگری';
        $fresh = $record->newQuery()->whereKey($record->getKey())->first();
        $when = $fresh?->getAttribute('updated_at') !== null ? PersianFormat::dateTime($fresh->getAttribute('updated_at')) : '';

        return trim("{$who} آن را {$when} ذخیره کرده است.");
    }
}
