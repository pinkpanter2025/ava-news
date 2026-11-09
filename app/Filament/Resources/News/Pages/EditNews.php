<?php

namespace App\Filament\Resources\News\Pages;

use App\Enums\NewsStatus;
use App\Filament\Concerns\GuardsConcurrentEdits;
use App\Filament\Concerns\OffersDraftRecovery;
use App\Filament\Resources\News\Actions\NewsWorkflowActions;
use App\Filament\Resources\News\NewsResource;
use App\Models\News;
use App\Models\User;
use App\Services\Cache\SiteCache;
use App\Services\News\NewsFormData;
use App\Services\News\RevisionRecorder;
use App\Services\Slider\SliderService;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditNews extends EditRecord
{
    use GuardsConcurrentEdits;
    use OffersDraftRecovery;

    protected static string $resource = NewsResource::class;

    public function mount(int|string $record): void
    {
        parent::mount($record);
        $this->initConcurrentEditGuard();
        $this->offerDraftRecovery();
    }

    protected function draftKey(): string
    {
        return 'news:'.$this->getRecord()->getKey();
    }

    protected function getHeaderActions(): array
    {
        return [
            NewsWorkflowActions::submit(),
            NewsWorkflowActions::publish(),
            NewsWorkflowActions::schedule(),
            NewsWorkflowActions::reject(),
            DeleteAction::make(),
            RestoreAction::make(),
            ForceDeleteAction::make(),
        ];
    }

    /**
     * فیلدهای دوزبانه به‌صورت آرایه {fa, en} و تصویر اصلی به‌صورت مسیر وارد فرم می‌شوند
     * (attributesToArray فقط ترجمه زبان فعلی را می‌دهد).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var News $news */
        $news = $this->getRecord();

        foreach (NewsFormData::TRANSLATED_FIELDS as $field) {
            $data[$field] = $news->getTranslations($field);
        }

        // کلمه کلیدی اصلی دوزبانه؛ جزو TRANSLATED_FIELDS نیست تا بازگردانی نسخه آن را پاک نکند
        $data['focus_keyword'] = $news->getTranslations('focus_keyword');

        // author_id در مدل Hidden است و attributesToArray آن را نمی‌دهد؛ فرم آن را صریحاً می‌خواهد
        $data['author_id'] = $news->author_id;

        $media = $news->featuredMedia;
        $data['featured_image'] = $media?->path;
        $data['featured_alt'] = $media?->getTranslations('alt') ?? [];
        // خبر منتشرشده: وضعیت واقعی اسلاید؛ خبر منتشرنشده: همان تیکی که دبیر زده تا هنگام انتشار وارد اسلایدر شود
        $data['show_in_slider'] = $news->status === NewsStatus::Published ? app(SliderService::class)->isInSlider($news) : $news->show_in_slider;

        return $data;
    }

    /**
     * برچسب‌ها توسط Filament بعد از ذخیره خبر همگام می‌شوند؛ اینجا در نسخه تاریخچه ثبت می‌شوند و کش سایت تازه می‌شود.
     */
    protected function afterSave(): void
    {
        /** @var News $news */
        $news = $this->getRecord();

        app(RevisionRecorder::class)->syncTags($news);
        app(SiteCache::class)->forgetNews((int) $news->getKey());
        $this->refreshConcurrentEditGuard();
        $this->clearDraft();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User && $record instanceof News, 403);

        return app(NewsFormData::class)->save($record, $data, $actor);
    }
}
