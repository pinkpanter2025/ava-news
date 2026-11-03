<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * لاگ صفحه‌های ۴۰۴
 *
 * @property int $id
 * @property string $path
 * @property int $hits
 * @property CarbonInterface $last_seen_at
 */
#[Fillable(['path', 'hits', 'last_seen_at'])]
class NotFoundLog extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'hits' => 'integer',
            'last_seen_at' => 'datetime',
        ];
    }
}
