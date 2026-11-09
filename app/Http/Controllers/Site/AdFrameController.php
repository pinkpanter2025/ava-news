<?php

namespace App\Http\Controllers\Site;

use App\Enums\AdSlotType;
use App\Http\Controllers\Controller;
use App\Models\AdSlot;
use App\Services\FeatureService;
use App\Services\Site\AdPayload;
use Illuminate\Http\Response;

/**
 * سند جدای تبلیغ کدی برای iframe (به‌جای srcdoc).
 *
 * چرا آدرس جدا: سند srcdoc سیاست امنیتی (CSP) صفحه‌ی مادر را به ارث می‌برد؛ CSP سخت سایت اسکریپت شبکه‌ی تبلیغاتی را
 * می‌بست و CSP شل برای تبلیغ، کل سایت را ناامن می‌کرد. این سند CSP خودش را دارد و با دستور sandbox در خود هدر
 * (حتی اگر کسی مستقیم بازش کند) مبدأ جدا و بی‌دسترسی به کوکی و DOM سایت می‌گیرد.
 */
class AdFrameController extends Controller
{
    public function __invoke(string $key, FeatureService $features, AdPayload $ads): Response
    {
        abort_unless($features->isEnabled('ads'), 404);

        $slot = AdSlot::query()->live()->where('key', $key)->where('type', AdSlotType::Code->value)->first();
        $code = trim((string) $slot?->code);
        abort_if($slot === null || $code === '', 404);

        return response($ads->document($code), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Content-Security-Policy' => 'sandbox '.AdPayload::IFRAME_SANDBOX."; default-src * data: blob: 'unsafe-inline' 'unsafe-eval'; frame-ancestors 'self'",
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, max-age=60',
            'X-Robots-Tag' => 'noindex',
        ]);
    }
}
