<?php

namespace App\Services\Ai\Pipeline;

use App\Services\Ai\Service\AiServiceClient;
use App\Services\Ai\Service\AiServiceException;

/**
 * انتظار کوتاه برای نتیجه‌ی یک کار تعاملی (آزمایش prompt، پیشنهاد سئو) که کاربر پای صفحه منتظرش است؛
 * برخلاف خط تولید خودکار که نتیجه را بعداً می‌گیرد.
 */
class RemoteJobWaiter
{
    public function __construct(private readonly AiServiceClient $client) {}

    /**
     * تا آماده شدن نتیجه (یا پایان مهلت) هر نیم ثانیه می‌پرسد.
     *
     * @return array<string, mixed>
     *
     * @throws AiServiceException
     */
    public function wait(string $remoteId): array
    {
        $deadline = microtime(true) + max(1, (int) config('automation.ai.sample_wait_seconds', 25));

        do {
            $remote = $this->client->fetch($remoteId);
            if (in_array($remote['status'] ?? '', ['done', 'failed'], true)) {
                return $remote;
            }
            usleep(500_000);
        } while (microtime(true) < $deadline);

        return ['status' => 'timeout', 'usage' => []];
    }

    /** بعد از دریافت، نتیجه از سرویس پاک می‌شود؛ خطا مهم نیست چون خودش بعد از مهلت پاک می‌شود */
    public function acknowledge(string $remoteId): void
    {
        try {
            $this->client->acknowledge($remoteId);
        } catch (AiServiceException) {
            // نتیجه خودش بعد از مهلت روی سرویس پاک می‌شود
        }
    }
}
