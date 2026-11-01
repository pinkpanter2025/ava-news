<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/** بازدید خام یک صفحه */
#[Fillable(['visitable_type', 'visitable_id', 'path', 'visitor_hash', 'referrer', 'visited_at'])]
class PageVisit extends Model
{
    /** این جدول created_at/updated_at ندارد؛ زمان رویداد در ستون اختصاصی ثبت می‌شود */
    public $timestamps = false;

    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'visited_at' => 'datetime',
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
