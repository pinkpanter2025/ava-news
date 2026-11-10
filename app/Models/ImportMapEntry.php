<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * نگاشت شناسه‌ی منبع (بکاپ) به شناسه‌ی مقصد.
 *
 * @property int $id
 * @property int $batch_id
 * @property string $entity news | category | tag | user | comment | page | redirect | media
 * @property string $source_key
 * @property int $target_id
 * @property bool $created
 * @property array<string, mixed>|null $meta اطلاعات تکمیلی (آدرس واقعی خبر در سایت قبلی، مسیر عکس، وضعیت دانلود)
 */
#[Fillable(['batch_id', 'entity', 'source_key', 'target_id', 'created', 'meta'])]
class ImportMapEntry extends Model
{
    protected $table = 'import_map';

    protected function casts(): array
    {
        return ['created' => 'boolean', 'meta' => 'array'];
    }
}
