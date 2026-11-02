<?php

namespace App\Services\Polls;

use App\Models\News;
use App\Models\Poll;
use App\Models\PollOption;
use App\Services\AdminActionException;
use App\Services\Support\LocalizedFields;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * قواعد حذف و ویرایش گزینه‌های نظرسنجی.
 *
 * چرا سرویس: فرم (Repeater)، دکمه‌ی حذف و هر مسیر دیگر باید یک قفل را رعایت کنند:
 * گزینه یا نظرسنجی دارای رأی هرگز حذف نمی‌شود، چون کلید خارجی poll_votes به آن‌ها cascade است و رأی‌ها نابود می‌شوند.
 * لایه‌ی آخر این قفل در PollObserver و PollOptionObserver است.
 */
class PollService
{
    /**
     * ذخیره‌ی خود نظرسنجی (سؤال، فعال بودن، تاریخ‌ها، اتصال به خبر)؛ گزینه‌ها جدا توسط فرم ذخیره می‌شوند.
     * چرا اعتبارسنجی اینجا هم هست: قاعده‌ی «پایان بعد از شروع» و وجود خبر نباید فقط به فرم تکیه کند.
     *
     * @param  array<string, mixed>  $data  question (fa,en)، is_active، news_id، starts_at، ends_at
     *
     * @throws AdminActionException
     */
    public function save(Poll $poll, array $data): Poll
    {
        $questions = LocalizedFields::clean($data['question'] ?? []);
        if (! isset($questions['fa'])) {
            throw new AdminActionException('سؤال فارسی نظرسنجی الزامی است.');
        }

        $startsAt = $this->parseDate($data['starts_at'] ?? null);
        $endsAt = $this->parseDate($data['ends_at'] ?? null);
        if ($startsAt !== null && $endsAt !== null && ! $endsAt->greaterThan($startsAt)) {
            throw new AdminActionException('تاریخ پایان باید بعد از تاریخ شروع باشد.');
        }

        $newsId = is_numeric($data['news_id'] ?? null) && (int) $data['news_id'] > 0 ? (int) $data['news_id'] : null;
        // خبر حذف‌نرم‌شده هم مجاز است (اتصال فقط نمایشی است)؛ شناسه‌ی ناموجود رد می‌شود
        if ($newsId !== null && ! News::query()->withTrashed()->whereKey($newsId)->exists()) {
            throw new AdminActionException('خبر انتخاب‌شده معتبر نیست.');
        }

        return DB::transaction(function () use ($poll, $questions, $startsAt, $endsAt, $newsId, $data): Poll {
            LocalizedFields::replace($poll, 'question', $questions);
            $poll->is_active = (bool) ($data['is_active'] ?? true);
            $poll->news_id = $newsId;
            $poll->starts_at = $startsAt;
            $poll->ends_at = $endsAt;
            $poll->save();

            return $poll;
        });
    }

    /**
     * حذف نظرسنجی (فقط بدون رأی).
     *
     * @throws AdminActionException
     */
    public function delete(Poll $poll): void
    {
        $reason = $poll->deletionBlockReason();
        if ($reason !== null) {
            throw new AdminActionException($reason);
        }

        if (! $poll->delete()) {
            throw new AdminActionException('حذف نظرسنجی انجام نشد.');
        }
    }

    /**
     * حذف یک گزینه (فقط بدون رأی).
     *
     * @throws AdminActionException
     */
    public function deleteOption(PollOption $option): void
    {
        $reason = $option->deletionBlockReason();
        if ($reason !== null) {
            throw new AdminActionException($reason);
        }

        if (! $option->delete()) {
            throw new AdminActionException('حذف گزینه انجام نشد.');
        }
    }

    /**
     * پیش از ذخیره‌ی فرم: گزینه‌ای که رأی دارد نباید از فهرست ارسالی حذف شده باشد.
     * چرا جدا از دکمه‌ی حذف Repeater: درخواست Livewire را می‌شود دستکاری کرد و گزینه را بی‌صدا از state برداشت.
     *
     * @param  list<int>  $keptOptionIds  شناسه‌ی گزینه‌های موجود در فرم ارسالی
     *
     * @throws AdminActionException
     */
    public function assertVotedOptionsKept(Poll $poll, array $keptOptionIds): void
    {
        $removed = $poll->options()
            ->whereNotIn('id', $keptOptionIds)
            ->get()
            ->filter(fn (PollOption $option): bool => $option->hasVotes());

        if ($removed->isNotEmpty()) {
            throw new AdminActionException('گزینه‌ی دارای رأی را نمی‌شود حذف کرد: '.$removed->map(fn (PollOption $option): string => '«'.$option->getTranslation('title', 'fa').'»')->implode('، '));
        }
    }

    /**
     * شناسه‌ی گزینه‌های موجود در state فرم (کلیدهای Repeater به شکل record-12).
     *
     * @param  array<array-key, mixed>  $repeaterState
     * @return list<int>
     */
    public static function optionIdsFromRepeaterState(array $repeaterState): array
    {
        $ids = [];

        foreach (array_keys($repeaterState) as $key) {
            if (is_string($key) && preg_match('/^record-(\d+)$/', $key, $matches) === 1) {
                $ids[] = (int) $matches[1];
            }
        }

        return $ids;
    }

    private function parseDate(mixed $value): ?CarbonInterface
    {
        if ($value instanceof CarbonInterface) {
            return $value;
        }

        return is_string($value) && trim($value) !== '' ? Carbon::parse($value) : null;
    }
}
