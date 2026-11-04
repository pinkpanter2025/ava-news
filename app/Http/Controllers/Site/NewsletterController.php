<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscriber;
use App\Services\Newsletter\PublicSubscription;
use App\Support\SiteText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** عضویت در خبرنامه: صفحه‌ی فرم، ثبت ایمیل و تأیید با لینک امضاشده */
class NewsletterController extends Controller
{
    public function show(): Response
    {
        abort_unless(feature('newsletter'), 404);

        return Inertia::render('site/newsletter');
    }

    public function subscribe(Request $request, PublicSubscription $subscription): RedirectResponse
    {
        abort_unless(feature('newsletter'), 404);

        $data = $request->validate([
            'email' => ['required', 'string', 'email:rfc', 'max:254'],
            // تله‌ی ربات: فیلد پنهان که آدم پر نمی‌کند
            'website' => ['nullable', 'max:0'],
        ]);

        $subscription->subscribe((string) $data['email']);

        return back();
    }

    /** لینک تأیید ایمیل (مسیر امضاشده)؛ نتیجه در یک صفحه‌ی پیام ساده نشان داده می‌شود */
    public function confirm(NewsletterSubscriber $subscriber, PublicSubscription $subscription): Response
    {
        $subscription->confirm($subscriber);

        return Inertia::render('site/message', ['title' => SiteText::pick('عضویت تأیید شد', 'Subscription confirmed'), 'text' => SiteText::pick('عضویت شما در خبرنامه تأیید شد. سپاسگزاریم.', 'Your newsletter subscription is confirmed. Thank you.')]);
    }
}
