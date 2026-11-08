<?php

namespace App\Services\Newsletter;

use App\Models\News;
use App\Services\SettingService;
use App\Support\EmailSwitch;
use App\Support\PersianFormat;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;

/**
 * خلاصه‌ی روزانه‌ی خبرنامه: خبرهای منتشرشده‌ی همان روز با لینک (لینک لغو عضویت را قالب ایمیل برای هر مشترک می‌گذارد).
 *
 * ساعت ارسال از تنظیم newsletter_digest_hour (۰ تا ۲۳؛ پیش‌فرض ۲۰). هر روز فقط یک‌بار ارسال می‌شود
 * (newsletter_digest_last_sent). با EMAIL_ENABLED=false هیچ ایمیلی نمی‌رود و فقط در لاگ ثبت می‌شود.
 */
class DailyDigest
{
    public const DEFAULT_HOUR = 20;

    public const MAX_NEWS = 10;

    public const HOUR_KEY = 'newsletter_digest_hour';

    public const LAST_SENT_KEY = 'newsletter_digest_last_sent';

    public function __construct(
        private readonly SettingService $settings,
        private readonly NewsletterSender $sender,
    ) {}

    public function hour(): int
    {
        $value = $this->settings->get(self::HOUR_KEY, self::DEFAULT_HOUR);

        return is_numeric($value) && (int) $value >= 0 && (int) $value <= 23 ? (int) $value : self::DEFAULT_HOUR;
    }

    /**
     * موضوع و متن خلاصه‌ی یک روز؛ null اگر آن روز خبری منتشر نشده است.
     *
     * @return array{subject: string, body: string, count: int}|null
     */
    public function build(CarbonInterface $day): ?array
    {
        $news = News::query()
            ->published()
            ->whereBetween('published_at', [$day->copy()->startOfDay(), $day->copy()->endOfDay()])
            ->orderByDesc('published_at')
            ->limit(self::MAX_NEWS)
            ->get(['id', 'title', 'slug']);

        if ($news->isEmpty()) {
            return null;
        }

        $lines = ['خبرهای منتشرشده‌ی امروز در آوا نیوز:', ''];
        foreach ($news as $item) {
            $lines[] = '• '.(string) $item->getTranslation('title', 'fa', false);
            $lines[] = '  '.url($item->publicPath('fa'));
            $lines[] = '';
        }

        return [
            'subject' => 'خلاصه‌ی اخبار '.PersianFormat::date($day, 'j F Y'),
            'body' => rtrim(implode("\n", $lines)),
            'count' => $news->count(),
        ];
    }

    /**
     * ارسال خلاصه‌ی روز؛ تعداد ایمیل صف‌شده (۰ یعنی چیزی ارسال نشد).
     * ایمیل خاموش: فقط لاگ، و «ارسال‌شده» ثبت نمی‌شود تا با روشن شدن ایمیل در همان روز بتوان فرستاد.
     */
    public function send(CarbonInterface $day): int
    {
        $digest = $this->build($day);

        if ($digest === null) {
            Log::info('Daily digest skipped: no news published today');

            return 0;
        }

        if (! EmailSwitch::enabled()) {
            Log::info('Daily digest not sent: email service is disabled', ['subject' => $digest['subject'], 'news' => $digest['count']]);

            return 0;
        }

        $queued = $this->sender->queueToActive($digest['subject'], $digest['body']);
        $this->settings->set(self::LAST_SENT_KEY, $day->toDateString());
        Log::info('Daily digest queued', ['recipients' => $queued, 'news' => $digest['count']]);

        return $queued;
    }

    /**
     * HTML پیش‌نمایش پنل: ایمیل با قالب واقعی داخل iframe با sandbox کامل (بدون اسکریپت)؛ چیزی ارسال نمی‌شود.
     * همه‌ی متن‌ها escape می‌شوند (عنوان خبر از ورودی کاربر است).
     */
    public function previewHtml(CarbonInterface $day): string
    {
        $digest = $this->build($day);

        if ($digest === null) {
            return '<p>امروز هنوز خبری منتشر نشده و خلاصه‌ای ارسال نمی‌شود.</p>';
        }

        $html = view('mail.newsletter', ['mailSubject' => $digest['subject'], 'messageBody' => $digest['body'], 'unsubscribeUrl' => '#'])->render();
        $note = EmailSwitch::enabled() ? '' : '<p>سرویس ایمیل خاموش است؛ این خلاصه فقط در لاگ ثبت می‌شود و ارسال نمی‌شود.</p>';

        return $note.'<iframe sandbox="" style="width:100%;height:480px;border:0" srcdoc="'.e($html).'"></iframe>';
    }

    public function alreadySent(CarbonInterface $day): bool
    {
        return $this->settings->get(self::LAST_SENT_KEY) === $day->toDateString();
    }
}
