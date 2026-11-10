<?php

namespace App\Http\Controllers\Site;

use App\Http\Controllers\Controller;
use App\Models\Poll;
use App\Models\PollOption;
use App\Models\PollVote;
use App\Support\SiteText;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** رأی دادن در نظرسنجی: عضو با شناسه، مهمان با آی‌پی؛ هر نفر یک بار (قید یکتا در دیتابیس) */
class PollVoteController extends Controller
{
    public function store(Request $request, int $poll): RedirectResponse
    {
        abort_unless(feature('polls'), 404);

        $model = Poll::query()
            ->whereKey($poll)->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('starts_at')->orWhere('starts_at', '<=', now()))
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', now()))
            // نظرسنجی متصل به خبر فقط وقتی رأی می‌گیرد که خبرش در سایت منتشر و دیدنی باشد
            // (پیش‌نویس، زمان‌بندی‌شده، ازانتشارخارج‌شده یا حذف‌شده: ۴۰۴، مثل خود صفحه‌ی خبر)
            ->where(fn ($query) => $query->whereNull('news_id')
                ->orWhereHas('news', fn ($news) => $news->withoutTrashed()->published()))
            ->firstOrFail();

        $data = $request->validate(['option' => ['required', 'integer']]);
        $option = PollOption::query()->where('poll_id', $model->id)->find((int) $data['option']);

        if ($option === null) {
            throw ValidationException::withMessages(['option' => SiteText::pick('گزینه‌ی انتخاب‌شده معتبر نیست.', 'The selected option is not valid.')]);
        }

        $user = $request->user();

        try {
            DB::transaction(function () use ($model, $option, $user, $request): void {
                PollVote::create([
                    'poll_id' => $model->id,
                    'poll_option_id' => $option->id,
                    'user_id' => $user?->id,
                    // رأی عضو با شناسه‌اش یکتاست؛ آی‌پی فقط برای رأی مهمان ثبت می‌شود
                    'ip' => $user === null ? (string) $request->ip() : null,
                ]);

                $option->increment('votes_count');
            });
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['option' => SiteText::pick('شما قبلاً در این نظرسنجی رأی داده‌اید.', 'You have already voted in this poll.')]);
        }

        return back();
    }
}
