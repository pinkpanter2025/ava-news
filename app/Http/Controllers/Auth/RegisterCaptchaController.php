<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\Captcha\CaptchaImageRenderer;
use App\Services\Captcha\CaptchaService;
use Illuminate\Http\Response;

/**
 * تصویر کپچای فرم ثبت‌نام عضو.
 * هر درخواست کد تازه می‌سازد و کد قبلی را باطل می‌کند؛ دکمه «کد جدید» فقط همین آدرس را دوباره می‌خواند.
 * حوزه (scope) جدا از ورود پنل است تا دو فرم در یک مرورگر همدیگر را باطل نکنند.
 */
class RegisterCaptchaController extends Controller
{
    public function __invoke(CaptchaService $captcha, CaptchaImageRenderer $renderer): Response
    {
        abort_unless($captcha->isEnabled(), 404);

        return response($renderer->render($captcha->generate(CaptchaService::SCOPE_REGISTER)), 200, [
            'Content-Type' => 'image/png',
            // no-store: تصویر کهنه با کد باطل‌شده یعنی ثبت‌نام ناموفق
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
