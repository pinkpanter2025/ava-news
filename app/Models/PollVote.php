<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** رأی ثبت‌شده در نظرسنجی */
#[Fillable(['poll_id', 'poll_option_id', 'user_id', 'ip'])]
#[Hidden(['ip'])]
class PollVote extends Model
{
    /** رابطه poll */
    public function poll(): BelongsTo
    {
        return $this->belongsTo(Poll::class);
    }

    /** رابطه option */
    public function option(): BelongsTo
    {
        return $this->belongsTo(PollOption::class, 'poll_option_id');
    }

    /** رابطه user */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
