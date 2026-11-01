<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** آمار بازدید روزانه */
#[Fillable(['visitable_type', 'visitable_id', 'date', 'views', 'unique_visitors'])]
class VisitDailyStat extends Model
{
    /** این جدول created_at/updated_at ندارد؛ زمان رویداد در ستون اختصاصی ثبت می‌شود */
    public $timestamps = false;

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'views' => 'integer',
            'unique_visitors' => 'integer',
        ];
    }

    /**
     * مدل مرتبط (چندریخت)
     *
     * @return MorphTo<Model, $this>
     */
    public function visitable(): MorphTo
    {
        return $this->morphTo();
    }
}
