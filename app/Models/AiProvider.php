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
 * @property string|null $thinking_on قالب JSON پارامتر thinking برای حالت روشن (خالی = پیش‌فرض)
 * @property string|null $thinking_off قالب JSON پارامتر thinking برای حالت خاموش (خالی = پیش‌فرض)
 * @property bool $is_active
 */
#[Fillable(['slug', 'name', 'base_url', 'auth_type', 'auth_header', 'extra_headers', 'timeout', 'thinking_on', 'thinking_off', 'is_active'])]
class AiProvider extends Model
{
    /** جدول قدیمی ai_providers (کار هوش مصنوعی ثبت‌شده) قبلاً حذف شده؛ نام جدا تا اشتباه نشود */
    protected $table = 'ai_custom_providers';

    public const SLUG_PREFIX = 'custom-';

    /** قالب پیش‌فرض thinking (همان رفتار قبل از قابل‌تنظیم شدن) */
    public const DEFAULT_THINKING_ON = '{"thinking": {"type": "enabled"}}';

    public const DEFAULT_THINKING_OFF = '{"thinking": {"type": "disabled"}}';

    /** کلیدهای سطح بالای بدنه‌ی درخواست که قالب thinking نباید عوض کند */
    public const RESERVED_PAYLOAD_KEYS = ['model', 'messages', 'max_tokens', 'response_format', 'stream', 'n', 'tools', 'tool_choice', 'functions', 'function_call'];

    /**
     * قالب JSON را به آرایه تبدیل می‌کند (null اگر نامعتبر است): شیء JSON، حداکثر ۲۰۰۰ نویسه، ۲۰ کلید سطح بالا، عمق ۴،
     * و بدون کلیدهای ممنوع (model، messages، …).
     *
     * @return array<string, mixed>|null
     */
    public static function parseThinkingTemplate(?string $json): ?array
    {
        $json = trim((string) $json);
        if ($json === '' || strlen($json) > 2000) {
            return null;
        }

        $decoded = json_decode($json, true, 4);
        if (! is_array($decoded) || $decoded === [] || array_is_list($decoded) || count($decoded) > 20) {
            return null;
        }

        foreach (array_keys($decoded) as $key) {
            if (in_array(strtolower((string) $key), self::RESERVED_PAYLOAD_KEYS, true)) {
                return null;
            }
        }

        return $decoded;
    }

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
