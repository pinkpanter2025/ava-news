<?php

namespace App\Services\Polls;

use App\Models\Poll;

/**
 * نتیجه‌ی نظرسنجی با درصد هر گزینه.
 *
 * چرا شمارش poll_votes و نه فقط votes_count: رأی ثبت‌شده (با قید یکتای کاربر/آی‌پی) منبع حقیقت است و
 * votes_count شمارنده‌ی کش است که ممکن است عقب بماند. شمارش با یک کوئری withCount برای همه گزینه‌ها انجام می‌شود (بدون N+1).
 */
final class PollResults
{
    /**
     * @return array{total: int, options: list<array{id: int, title: string, votes: int, percent: float}>}
     */
    public static function for(Poll $poll): array
    {
        $options = $poll->options()->withCount('votes')->get();

        $total = (int) $options->sum('votes_count');

        $rows = [];
        foreach ($options as $option) {
            $votes = (int) $option->getAttribute('votes_count');

            $rows[] = [
                'id' => (int) $option->getKey(),
                'title' => $option->getTranslation('title', 'fa'),
                'votes' => $votes,
                // یک رقم اعشار؛ جمع درصدها ممکن است به‌خاطر گرد کردن ۱۰۰ دقیق نباشد
                'percent' => $total > 0 ? round($votes / $total * 100, 1) : 0.0,
            ];
        }

        return ['total' => $total, 'options' => $rows];
    }
}
