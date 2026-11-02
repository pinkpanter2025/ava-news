<?php

namespace App\Filament\Resources\NewsletterSubscribers\Pages;

use App\Filament\Resources\NewsletterSubscribers\NewsletterSubscriberResource;
use App\Services\Newsletter\NewsletterService;
use App\Support\PersianFormat;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;

/** فهرست مشترکین با آمار کل، تأییدشده و لغوشده زیر عنوان */
class ListNewsletterSubscribers extends ListRecords
{
    protected static string $resource = NewsletterSubscriberResource::class;

    public function getSubheading(): string|Htmlable|null
    {
        $stats = app(NewsletterService::class)->stats();

        return 'کل: '.PersianFormat::number($stats['total'])
            .' | تأییدشده: '.PersianFormat::number($stats['confirmed'])
            .' | لغوشده: '.PersianFormat::number($stats['unsubscribed']);
    }
}
