<?php

namespace App\Http\Controllers\Newsletter;

use App\Http\Controllers\Controller;
use App\Models\NewsletterSubscriber;
use Illuminate\Contracts\View\View;

/**
 * لغو عضویت خبرنامه از لینک داخل ایمیل.
 * لینک امضاشده (signed) است: بدون امضا کسی نمی‌تواند با حدس شناسه، عضویت دیگران را لغو کند.
 * لغو برگشت‌پذیر است (unsubscribed_at پر می‌شود، ردیف حذف نمی‌شود) و دوباره زدن لینک بی‌اثر است.
 */
class UnsubscribeController extends Controller
{
    public function __invoke(NewsletterSubscriber $subscriber): View
    {
        if ($subscriber->unsubscribed_at === null) {
            $subscriber->unsubscribed_at = now();
            $subscriber->save();
        }

        return view('newsletter.unsubscribed');
    }
}
