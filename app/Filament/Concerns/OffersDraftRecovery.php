<?php

namespace App\Filament\Concerns;

use App\Models\FormDraft;
use App\Models\User;
use App\Services\Drafts\FormDrafts;
use App\Support\PersianFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Livewire\Attributes\On;

/**
 * بازیابی پیش‌نویس خودکار در فرم‌های ساخت/ویرایش (خبر، صفحه‌ی ثابت).
 *
 * اسکریپت پنل (public/js/admin/session-guard.js) هر ۳۰ ثانیه و هنگام بستن تب یا قطع اینترنت، داده‌ی فرم را در مرورگر
 * و سرور ذخیره می‌کند. اینجا هنگام باز شدن فرم، اگر پیش‌نویسی تازه‌تر از آخرین ذخیره‌ی نهایی باشد، پیشنهاد
 * «بازیابی پیش‌نویس ذخیره‌شده» با زمانش داده می‌شود. بعد از ذخیره‌ی نهایی پیش‌نویس پاک می‌شود.
 */
trait OffersDraftRecovery
{
    /** کلید فرم: news:new، news:12، page:3 و ... */
    abstract protected function draftKey(): string;

    /** زمان آخرین ذخیره‌ی نهایی رکورد (برای فرم ساخت null) */
    protected function draftRecordTimestamp(): ?int
    {
        // فرم ساخت هنوز رکورد ندارد (record خالی است)
        $record = $this->record;
        $updatedAt = $record instanceof Model ? $record->getAttribute('updated_at') : null;

        return $updatedAt?->getTimestamp();
    }

    protected function offerDraftRecovery(): void
    {
        $draft = $this->currentDraft();
        if ($draft === null) {
            return;
        }

        Notification::make()
            ->info()
            ->title('پیش‌نویس ذخیره‌شده موجود است')
            ->body('از '.PersianFormat::dateTime($draft->saved_at).' پیش‌نویسی از همین فرم ذخیره شده که هنوز ثبت نهایی نشده است.')
            ->persistent()
            ->actions([
                Action::make('restoreDraft')->label('بازیابی پیش‌نویس')->button()->dispatch('ava-draft-restore')->close(),
                Action::make('discardDraft')->label('نادیده گرفتن')->color('gray')->dispatch('ava-draft-discard')->close(),
            ])
            ->send();
    }

    #[On('ava-draft-restore')]
    public function restoreDraft(): void
    {
        $draft = $this->currentDraft();
        if ($draft === null) {
            return;
        }

        // فیلدهای فایل در پیش‌نویس نیستند؛ مقدار فعلی‌شان (مثل تصویر اصلی) دست نمی‌خورد
        $this->form->fill(array_replace((array) ($this->data ?? []), $draft->data));
        Notification::make()->success()->title('پیش‌نویس بازیابی شد')->body('برای ثبت نهایی، دکمه‌ی ذخیره را بزنید.')->send();
    }

    #[On('ava-draft-discard')]
    public function discardDraft(): void
    {
        $this->clearDraft();
    }

    /** اسکریپت پنل پیش‌نویس محلی تازه‌تری (مثلاً از زمان قطع اینترنت) را به سرور فرستاده؛ دوباره پیشنهاد بده */
    #[On('ava-draft-uploaded')]
    public function draftUploaded(): void
    {
        $this->offerDraftRecovery();
    }

    /** بعد از ذخیره‌ی نهایی: پیش‌نویس سرور پاک و به مرورگر هم خبر داده می‌شود */
    protected function clearDraft(): void
    {
        $user = Filament::auth()->user();
        if ($user instanceof User) {
            app(FormDrafts::class)->forget($user, $this->draftKey());
        }
        $this->dispatch('ava-draft-cleared', key: $this->draftKey());
    }

    /** نشانگر پنهان پایین فرم که اسکریپت ذخیره‌ی خودکار از آن کلید و زمان‌ها را می‌خواند */
    public function getFooter(): ?View
    {
        return view('filament.admin.draft-marker', [
            'draftKey' => $this->draftKey(),
            'serverAt' => $this->currentDraft()?->saved_at->getTimestamp() ?? 0,
            'recordAt' => $this->draftRecordTimestamp() ?? 0,
        ]);
    }

    private function currentDraft(): ?FormDraft
    {
        $user = Filament::auth()->user();
        if (! $user instanceof User) {
            return null;
        }

        $draft = app(FormDrafts::class)->find($user, $this->draftKey());
        $recordAt = $this->draftRecordTimestamp();

        // پیش‌نویسِ قدیمی‌تر از آخرین ذخیره‌ی نهایی ارزشی ندارد
        return $draft !== null && ($recordAt === null || $draft->saved_at->getTimestamp() > $recordAt) ? $draft : null;
    }
}
