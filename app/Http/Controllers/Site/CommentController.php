<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Comment;
use App\Models\News;
use App\Services\Captcha\CaptchaService;
use App\Services\Site\ArticlePageData;
use App\Support\SiteText;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** ثبت نظر روی خبر: مهمان با کپچا، عضو بدون کپچا؛ همه‌ی نظرها «منتظر تأیید» ذخیره می‌شوند */
class CommentController extends Controller
{
    /** همان نظر تکراری از یک آی‌پی در این مدت (دقیقه) دوباره ثبت نمی‌شود */
    private const DUPLICATE_WINDOW_MINUTES = 10;

    public function store(Request $request, int $id, ArticlePageData $pages, CaptchaService $captcha): RedirectResponse
    {
        abort_unless(feature('comments'), 404);

        $news = $pages->find($id, 'fa');
        abort_if($news === null, 404);

        $guest = $request->user() === null;
        $data = $request->validate([
            'name' => ['nullable', 'string', 'max:60'],
            'email' => ['nullable', 'email', 'max:120'],
            'body' => ['required', 'string', 'min:3', 'max:'.Comment::MAX_BODY_LENGTH],
            // تله‌ی ربات: فیلد پنهان که آدم هرگز پر نمی‌کند
            'website' => ['nullable', 'max:0'],
            'captcha' => [$guest && $captcha->isEnabled() ? 'required' : 'nullable', 'string', 'max:10'],
        ]);

        if ($guest && $captcha->isEnabled() && ! $captcha->verify($data['captcha'] ?? null, CaptchaService::SCOPE_COMMENT)) {
            throw ValidationException::withMessages(['captcha' => SiteText::pick('کد امنیتی درست نیست.', 'The security code is incorrect.')]);
        }

        $this->saveComment($news, $request, $data);

        return back()->with('status', 'comment-pending');
    }

    /** @param array<string, mixed> $data */
    private function saveComment(News $news, Request $request, array $data): void
    {
        $comment = new Comment;
        // متن از مدل می‌گذرد تا پاک‌سازی (حذف تگ) قبل از مقایسه‌ی تکراری بودن اعمال شود
        $comment->body = (string) $data['body'];
        $ip = (string) $request->ip();

        $duplicate = Comment::query()
            ->where('news_id', $news->id)->where('ip', $ip)
            ->where('created_at', '>=', now()->subMinutes(self::DUPLICATE_WINDOW_MINUTES))
            ->where('body', $comment->body)
            ->exists();

        if ($duplicate) {
            return; // بدون خطا: ارسال دوباره‌ی همان متن فقط نادیده گرفته می‌شود
        }

        $guest = $request->user() === null;
        $comment->news_id = $news->id;
        $comment->user_id = $request->user()?->id;
        $comment->guest_name = $guest ? ($data['name'] ?? null) : null;
        $comment->guest_email = $guest ? ($data['email'] ?? null) : null;
        $comment->ip = $ip;
        $comment->save();
    }
}
