<?php

namespace App\Services\Ai;

use App\Models\AiProvider;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * دکمه «تست اتصال»: یک درخواست خیلی کوتاه (چند توکن) به ارائه‌دهنده.
 *
 * چرا محدودیت تعداد: هر تست پول واقعی هزینه می‌کند و کلیک پشت‌سرهم یا یک حساب مخرب نباید هزینه بسازد.
 * نتیجه فقط {ok, message} است؛ پیام خطا از AiException می‌آید که کلید API ندارد.
 */
class AiConnectionTester
{
    /** سقف تست در دقیقه برای هر کاربر */
    public const MAX_PER_MINUTE = 6;

    /** سقف توکن خروجی تست */
    private const TEST_MAX_TOKENS = 16;

    public function __construct(private readonly AiDriverRegistry $registry) {}

    /**
     * @return array{ok: bool, message: string}
     */
    public function test(AiProvider $provider, User $actor): array
    {
        $limiterKey = 'ai-connection-test:'.$actor->getKey();

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_PER_MINUTE)) {
            return ['ok' => false, 'message' => 'تعداد تست‌ها زیاد است؛ یک دقیقه بعد دوباره امتحان کنید.'];
        }
        RateLimiter::hit($limiterKey, 60);

        $driver = $this->registry->find($provider->driver);
        if ($driver === null) {
            return ['ok' => false, 'message' => 'درایور این ارائه‌دهنده پیدا نشد.'];
        }

        try {
            $result = $driver->chat($provider, 'You are a connection test. Reply with the single word OK.', 'ping', self::TEST_MAX_TOKENS);
        } catch (AiException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        return [
            'ok' => true,
            'message' => 'اتصال برقرار است. توکن ورودی: '.$result->tokensIn.'، توکن خروجی: '.$result->tokensOut.'.',
        ];
    }
}
