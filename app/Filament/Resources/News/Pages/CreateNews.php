<?php

namespace App\Filament\Resources\News\Pages;

use App\Filament\Concerns\OffersDraftRecovery;
use App\Filament\Resources\News\NewsResource;
use App\Models\News;
use App\Models\User;
use App\Services\Cache\SiteCache;
use App\Services\News\NewsFormData;
use App\Services\News\RevisionRecorder;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateNews extends CreateRecord
{
    use OffersDraftRecovery;

    protected static string $resource = NewsResource::class;

    public function mount(): void
    {
        parent::mount();
        $this->offerDraftRecovery();
    }

    protected function draftKey(): string
    {
        return 'news:new';
    }

    /**
     * ساخت خبر از مسیر مرکزی NewsFormData تا قواعد سمت سرور (نامک، نویسنده، وضعیت پیش‌نویس، فوری) اجرا شود.
     *
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        $actor = auth()->user();
        abort_unless($actor instanceof User, 403);

        return app(NewsFormData::class)->save(null, $data, $actor);
    }

    /** برچسب‌ها بعد از ساخت خبر همگام می‌شوند؛ نسخه اول تاریخچه با آن‌ها تکمیل می‌شود */
    protected function afterCreate(): void
    {
        /** @var News $news */
        $news = $this->getRecord();

        app(RevisionRecorder::class)->syncTags($news);
        app(SiteCache::class)->forgetNews((int) $news->getKey());
        $this->clearDraft();
    }
}
