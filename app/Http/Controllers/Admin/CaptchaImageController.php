<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Captcha\CaptchaImageRenderer;
use App\Services\Captcha\CaptchaService;
use Illuminate\Http\Response;

/**
 * تصویر کپچای صفحه ورود پنل.
 * هر درخواست یک کد تازه می‌سازد و کد قبلی را باطل می‌کند؛ پس دکمه «کد جدید» فقط همین آدرس را دوباره می‌خواند.
 * این مسیر داخل مسیر محرمانه پنل ثبت شده تا هیچ مسیر عمومی جدیدی (و نشانه‌ای از وجود پنل) ساخته نشود.
 */
class CaptchaImageController extends Controller
{
    public function __invoke(CaptchaService $captcha, CaptchaImageRenderer $renderer): Response
    {
        abort_unless($captcha->isEnabled(), 404);

        return response($renderer->render($captcha->generate()), 200, [
            'Content-Type' => 'image/png',
            // no-store: مرورگر و پراکسی تصویر را نگه ندارند؛ تصویر کهنه با کد باطل‌شده یعنی ورود ناموفق
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
            'Pragma' => 'no-cache',
            'Expires' => '0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
