<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Services\Captcha\CaptchaImageRenderer;
use App\Services\Captcha\CaptchaService;
use Illuminate\Http\Response;

/**
 * تصویر کپچای فرم‌های عمومی (نظر، تماس) با حوزه‌ی جدا برای هر فرم
 * تا چند فرم در یک مرورگر همدیگر را باطل نکنند. هر درخواست کد تازه می‌سازد.
 */
class CaptchaImageController extends Controller
{
    public function __invoke(string $scope, CaptchaService $captcha, CaptchaImageRenderer $renderer): Response
    {
        abort_unless($captcha->isEnabled() && in_array($scope, CaptchaService::PUBLIC_FORM_SCOPES, true), 404);

        return response($renderer->render($captcha->generate($scope)), 200, [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
