<?php

namespace App\Services\Contact;

use App\Mail\ContactReplyMail;
use App\Models\ContactMessage;
use App\Models\User;
use App\Services\AdminActionException;
use App\Services\Content\ContentSanitizer;
use App\Support\EmailSwitch;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;

/**
 * خوانده/نخوانده کردن و پاسخ ایمیلی به پیام‌های تماس.
 *
 * چرا سرویس: پاسخ باید اعتبارسنجی ایمیل و موضوع (جلوگیری از header injection)، صف، ثبت «پاسخ داده شد» و لاگ را
 * یک‌جا و بدون وابستگی به فرم انجام دهد. حذف پیام اینجا نیست: جدول حذف نرم ندارد و فقط مدیر کل (policy) می‌تواند.
 */
class ContactMessageService
{
    /** سقف طول متن پاسخ (نویسه) */
    public const MAX_REPLY_LENGTH = 5000;

    /** سقف طول موضوع ایمیل (نویسه) */
    private const MAX_SUBJECT_LENGTH = 200;

    public function __construct(private readonly ContentSanitizer $sanitizer) {}

    /** خوانده‌شدن با باز کردن پیام؛ فقط اگر هنوز نخوانده است ذخیره می‌شود (بدون نوشتن بی‌دلیل) */
    public function markRead(ContactMessage $message): ContactMessage
    {
        return $this->setRead($message, true);
    }

    public function markUnread(ContactMessage $message): ContactMessage
    {
        return $this->setRead($message, false);
    }

    /**
     * پاسخ با ایمیل. ایمیل در صف می‌رود و ثبت «پاسخ داده شد» (زمان، پاسخ‌دهنده، متن) همین‌جا انجام می‌شود.
     * اگر صف در دسترس نباشد تراکنش برمی‌گردد و پیام «پاسخ داده‌نشده» می‌ماند.
     * با خاموش بودن سرویس ایمیل (EMAIL_ENABLED) رد می‌شود؛ در آن حالت فقط ثبت پاسخ متنی ممکن است.
     *
     * @throws AdminActionException
     */
    public function reply(ContactMessage $message, string $body, User $actor): ContactMessage
    {
        $this->authorizeReply($message, $actor);

        if (! EmailSwitch::enabled()) {
            throw new AdminActionException(EmailSwitch::DISABLED_MESSAGE.'؛ فقط می‌توانید پاسخ را ثبت کنید.');
        }

        $email = $this->validatedEmail($message->email);
        $replyBody = $this->cleanReplyBody($body);

        DB::transaction(function () use ($message, $replyBody, $actor, $email): void {
            $this->markReplied($message, $replyBody, $actor);

            Mail::to($email)->queue(new ContactReplyMail(
                mailSubject: $this->replySubject($message->subject),
                recipientName: $this->sanitizer->singleLineText($message->name),
                replyBody: $replyBody,
                originalBody: $this->sanitizer->multilineText($message->body),
            ));
        });

        $this->logReply($message, $actor, 'replied', 'پاسخ به پیام تماس');

        return $message;
    }

    /**
     * ثبت پاسخ متنی بدون ارسال ایمیل (مثلاً وقتی با تلفن جواب داده شده یا سرویس ایمیل خاموش است).
     * همان «پاسخ داده شد» را ثبت می‌کند تا پیام در صف کار نماند.
     *
     * @throws AdminActionException
     */
    public function recordReply(ContactMessage $message, string $body, User $actor): ContactMessage
    {
        $this->authorizeReply($message, $actor);

        $replyBody = $this->cleanReplyBody($body);

        DB::transaction(fn () => $this->markReplied($message, $replyBody, $actor));

        $this->logReply($message, $actor, 'reply_recorded', 'ثبت پاسخ متنی به پیام تماس (بدون ایمیل)');

        return $message;
    }

    /** @throws AdminActionException */
    private function authorizeReply(ContactMessage $message, User $actor): void
    {
        if (! Gate::forUser($actor)->allows('reply', $message)) {
            throw new AdminActionException($message->isReplied()
                ? 'به این پیام قبلاً پاسخ داده شده است.'
                : 'شما اجازه پاسخ به پیام‌های تماس را ندارید.');
        }
    }

    /**
     * متن پاسخ را متن ساده می‌کند و طول را می‌سنجد.
     *
     * @throws AdminActionException
     */
    private function cleanReplyBody(string $body): string
    {
        $replyBody = $this->sanitizer->multilineText($body);

        if ($replyBody === '') {
            throw new AdminActionException('متن پاسخ نمی‌تواند خالی باشد.');
        }
        if (mb_strlen($replyBody) > self::MAX_REPLY_LENGTH) {
            throw new AdminActionException('متن پاسخ حداکثر '.self::MAX_REPLY_LENGTH.' نویسه می‌تواند باشد.');
        }

        return $replyBody;
    }

    private function markReplied(ContactMessage $message, string $replyBody, User $actor): void
    {
        $message->replied_at = now();
        $message->replied_by = $actor->getKey();
        $message->reply_body = $replyBody;
        $message->is_read = true;
        $message->save();
    }

    /** آدرس ایمیل مخاطب در لاگ نمی‌آید (داده شخصی) */
    private function logReply(ContactMessage $message, User $actor, string $event, string $description): void
    {
        activity('contact')
            ->performedOn($message)
            ->causedBy($actor)
            ->event($event)
            ->withProperties(['message_id' => $message->getKey()])
            ->log($description);
    }

    /**
     * موضوع پاسخ: «Re: ...» بدون کاراکتر خط جدید یا کنترلی (header injection) و با طول محدود.
     */
    public function replySubject(string $original): string
    {
        $clean = $this->sanitizer->singleLineText($original);
        // پیش‌نویس «Re:» تکراری نشود
        $clean = (string) preg_replace('/^(re:\s*)+/i', '', $clean);
        $clean = mb_substr($clean, 0, self::MAX_SUBJECT_LENGTH);

        return 'Re: '.$clean;
    }

    /**
     * ایمیل مخاطب را قبل از ارسال می‌سنجد.
     * چرا: ایمیل از فرم عمومی آمده و ممکن است CR/LF یا کاراکتر نامعتبر داشته باشد؛ filter_var هر دو را رد می‌کند.
     *
     * @throws AdminActionException
     */
    private function validatedEmail(string $email): string
    {
        $email = trim($email);

        if (mb_strlen($email) > 254 || filter_var($email, FILTER_VALIDATE_EMAIL) === false || preg_match('/[\r\n]/', $email) === 1) {
            throw new AdminActionException('ایمیل این پیام معتبر نیست و پاسخی ارسال نشد.');
        }

        return $email;
    }

    private function setRead(ContactMessage $message, bool $read): ContactMessage
    {
        if ($message->is_read !== $read) {
            $message->is_read = $read;
            $message->save();
        }

        return $message;
    }
}
