<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * ارائه‌دهنده‌ی هوش مصنوعی سفارشی (سازگار با OpenAI chat completions) که مدیر کل می‌سازد.
 * کلید API اینجا نیست (فقط روی سرویس هوش مصنوعی، رمزنگاری‌شده)؛ هدرهای اضافه با کلید برنامه رمزنگاری می‌شوند.
 *
 * @property int $id
 * @property string $slug
 * @property string $name
 * @property string $base_url
 * @property string $auth_type bearer یا header
 * @property string|null $auth_header
 * @property array<string, string>|null $extra_headers
 * @property int $timeout
 * @property bool $is_active
 */
#[Fillable(['slug', 'name', 'base_url', 'auth_type', 'auth_header', 'extra_headers', 'timeout', 'is_active'])]
class AiProvider extends Model
{
    /** جدول قدیمی ai_providers (کار هوش مصنوعی ثبت‌شده) قبلاً حذف شده؛ نام جدا تا اشتباه نشود */
    protected $table = 'ai_custom_providers';

    public const SLUG_PREFIX = 'custom-';

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'extra_headers' => 'encrypted:array',
            'timeout' => 'integer',
            'is_active' => 'boolean',
        ];
    }
}
