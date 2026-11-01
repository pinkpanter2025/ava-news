<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Translatable\HasTranslations;

/** نظرسنجی */
#[Fillable(['question', 'is_active', 'starts_at', 'ends_at'])]
class Poll extends Model
{
    use HasTranslations;

    /**
     * فیلدهای دوزبانه (کلیدهای fa و en)
     *
     * @var list<string>
     */
    public array $translatable = ['question'];

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /**
     * رابطه options
     *
     * @return HasMany<PollOption, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(PollOption::class);
    }

    /**
     * رابطه votes
     *
     * @return HasMany<PollVote, $this>
     */
    public function votes(): HasMany
    {
        return $this->hasMany(PollVote::class);
    }
}
