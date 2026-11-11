<?php

namespace App\Console\Commands;

use App\Services\Ai\AiReadiness;
use App\Services\Ai\Pipeline\AiPipeline;
use App\Services\FeatureService;
use Illuminate\Console\Command;

/**
 * هر دقیقه از scheduler: نتیجه‌ی کارهای قبلی را می‌گیرد و خبرهای خام جدید را به سرویس هوش مصنوعی می‌فرستد.
 * با خاموش بودن ویژگی «خط تولید هوش مصنوعی» هیچ کاری نمی‌کند. خبر ساخته‌شده همیشه «منتظر تأیید» است.
 */
class RunAiPipelineCommand extends Command
{
    protected $signature = 'ava:ai-pipeline';

    protected $description = 'Collect finished AI jobs into pending news and dispatch new raw RSS items';

    public function handle(FeatureService $features, AiPipeline $pipeline, AiReadiness $readiness): int
    {
        if (! $features->isEnabled('ai_pipeline')) {
            $this->info('The AI pipeline is disabled.');

            return self::SUCCESS;
        }

        $created = $pipeline->collect();

        // ارائه‌دهنده‌ی واقعی با کلید نیست: بازنویسی نمی‌شود؛ خبر «متن خام منبع – نیاز به بازنویسی» ساخته می‌شود
        if ($readiness->realProviderReady()) {
            $sent = $pipeline->dispatchNew();
            $this->info("Collected {$created} news, dispatched {$sent} jobs.");

            return self::SUCCESS;
        }

        $raw = $pipeline->createRawFromNew();
        $this->info("Collected {$created} news, created {$raw} raw-source news (no real AI provider key).");

        return self::SUCCESS;
    }
}
