<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * یک بار اجرای ava:import-sqlite.
 *
 * @property int $id
 * @property string $file_name
 * @property string $file_hash
 * @property string $status running | completed | failed | rolled_back
 * @property array<string, mixed>|null $options
 * @property array<string, mixed>|null $report
 * @property Carbon|null $started_at
 * @property Carbon|null $finished_at
 * @property Carbon|null $rolled_back_at
 */
#[Fillable(['file_name', 'file_hash', 'status', 'options', 'report', 'started_at', 'finished_at', 'rolled_back_at'])]
class ImportBatch extends Model
{
    public const RUNNING = 'running';

    public const COMPLETED = 'completed';

    public const FAILED = 'failed';

    public const ROLLED_BACK = 'rolled_back';

    protected function casts(): array
    {
        return [
            'options' => 'array',
            'report' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'rolled_back_at' => 'datetime',
        ];
    }

    /** @return HasMany<ImportMapEntry, $this> */
    public function entries(): HasMany
    {
        return $this->hasMany(ImportMapEntry::class, 'batch_id');
    }
}
