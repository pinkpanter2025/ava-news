<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Services\Captcha\CaptchaService;
use App\Services\Content\ContentSanitizer;
use App\Support\SiteText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/** صفحه‌ی تماس با ما و ثبت پیام (کپچای تصویری + محدودیت ارسال + تله‌ی ربات) */
class ContactController extends Controller
{
    public function show(CaptchaService $captcha): Response
    {
        return Inertia::render('site/contact', ['captcha' => $captcha->isEnabled()]);
    }

    public function store(Request $request, CaptchaService $captcha, ContentSanitizer $sanitizer): RedirectResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:100'],
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            'subject' => ['required', 'string', 'min:3', 'max:150'],
            'body' => ['required', 'string', 'min:10', 'max:3000'],
            'website' => ['nullable', 'max:0'],
            'captcha' => [$captcha->isEnabled() ? 'required' : 'nullable', 'string', 'max:10'],
        ]);

        if ($captcha->isEnabled() && ! $captcha->verify($data['captcha'] ?? null, CaptchaService::SCOPE_CONTACT)) {
            throw ValidationException::withMessages(['captcha' => SiteText::pick('کد امنیتی درست نیست.', 'The security code is incorrect.')]);
        }

        $message = new ContactMessage;
        // همه‌ی متن‌ها قبل از ذخیره پاک‌سازی می‌شوند (بدون تگ؛ موضوع تک‌خطی چون در ایمیل پاسخ می‌نشیند)
        $message->name = $sanitizer->singleLineText((string) $data['name']);
        $message->email = (string) $data['email'];
        $message->subject = $sanitizer->singleLineText((string) $data['subject']);
        $message->body = $sanitizer->multilineText((string) $data['body']);
        $message->save();

        return back();
    }
}
