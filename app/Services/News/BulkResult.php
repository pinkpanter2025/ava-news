<?php

namespace App\Services\News;

use App\Models\News;

/**
 * نتیجه عملیات گروهی روی خبرها: کدام موفق شد و کدام به چه دلیلی نه.
 * چرا جدا: عملیات گروهی نباید با اولین خطا متوقف شود و کاربر باید گزارش دقیق ببیند.
 */
final class BulkResult
{
    /** @var list<News> */
    public array $succeeded = [];

    /** @var list<array{news: News, reason: string}> */
    public array $failed = [];

    public function addSuccess(News $news): void
    {
        $this->succeeded[] = $news;
    }

    public function addFailure(News $news, string $reason): void
    {
        $this->failed[] = ['news' => $news, 'reason' => $reason];
    }
}
