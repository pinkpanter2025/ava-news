<?php

namespace App\Models;

use App\Observers\RedirectObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;

/**
 * ریدایرکت
 *
 * @property int $id
 * @property string $from_path مسیر مبدأ (رمزگشایی‌شده، بدون query)
 * @property string $to_path مسیر داخلی یا آدرس کامل http/https
 * @property int $status_code ۳۰۱ یا ۳۰۲
 * @property int $hits
 */
#[ObservedBy(RedirectObserver::class)]
#[Fillable(['from_path', 'to_path', 'status_code', 'hits'])]
class Redirect extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'status_code' => 'integer',
            'hits' => 'integer',
        ];
    }
}
