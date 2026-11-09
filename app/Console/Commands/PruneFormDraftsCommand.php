<?php

namespace App\Console\Commands;

use App\Models\FormDraft;
use App\Services\Drafts\FormDrafts;
use Illuminate\Console\Command;

/** پاک کردن پیش‌نویس‌های خودکار رهاشده‌ی قدیمی‌تر از ۳۰ روز (پیش‌نویس ذخیره‌شده‌ی نهایی همان لحظه پاک می‌شود) */
class PruneFormDraftsCommand extends Command
{
    protected $signature = 'ava:prune-drafts';

    protected $description = 'Delete abandoned panel form drafts older than '.FormDraft::RETENTION_DAYS.' days';

    public function handle(FormDrafts $drafts): int
    {
        $this->info('Deleted '.$drafts->prune().' old drafts.');

        return self::SUCCESS;
    }
}
