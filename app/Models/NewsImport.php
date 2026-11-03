<?php

namespace App\Models;

use App\Enums\NewsImportStatus;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * یک ایمپورت اکسل اخبار
 *
 * @property int $id
 * @property int|null $user_id
 * @property string $original_name
 * @property string $path
 * @property NewsImportStatus $status
 * @property int $total_rows
 * @property int $imported_rows
 * @property int $failed_rows
 * @property list<array{row: int, message: string}>|null $errors
 * @property string|null $error_message
 * @property CarbonInterface|null $started_at
 * @property CarbonInterface|null $finished_at
 */
#[Fillable(['user_id', 'original_name', 'path', 'status', 'total_rows', 'imported_rows', 'failed_rows', 'errors', 'error_message', 'started_at', 'finished_at'])]
#[Hidden(['path'])]
class NewsImport extends Model
{
    /** سقف تعداد خطاهای ذخیره‌شده؛ فایل ۵۰۰ ردیفی هم حداکثر همین‌قدر خطا دارد */
    public const MAX_STORED_ERRORS = 500;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'status' => NewsImportStatus::class,
            'total_rows' => 'integer',
            'imported_rows' => 'integer',
            'failed_rows' => 'integer',
            'errors' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /** @var array<string, mixed> */
    protected $attributes = [
        'status' => 'queued',
        'total_rows' => 0,
        'imported_rows' => 0,
        'failed_rows' => 0,
    ];

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
