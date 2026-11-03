<?php

namespace App\Models;

use App\Observers\AiProviderObserver;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * ارائه‌دهنده هوش مصنوعی
 *
 * @property int $id
 * @property string $name
 * @property string $driver
 * @property string $model
 * @property string|null $api_key کلید رمزنگاری‌شده در دیتابیس (cast encrypted)؛ هرگز در JSON، فرم یا لاگ نمی‌آید
 * @property bool $is_active
 * @property bool $is_default
 */
#[ObservedBy(AiProviderObserver::class)]
#[Fillable(['name', 'driver', 'model', 'api_key', 'is_active', 'is_default'])]
#[Hidden(['api_key'])]
class AiProvider extends Model
{
    /** تبدیل نوع ستون‌ها */
    protected function casts(): array
    {
        return [
            'api_key' => 'encrypted',
            'is_active' => 'boolean',
            'is_default' => 'boolean',
        ];
    }

    /**
     * کلید خام برای ارسال درخواست به ارائه‌دهنده (فقط در درایورها استفاده شود).
     * اگر کلید ثبت نشده یا با کلید برنامه (APP_KEY) قابل رمزگشایی نباشد null است.
     */
    public function plainKey(): ?string
    {
        // مقدار خام (رمزنگاری‌شده) جاری مدل؛ رمزگشایی صریح تا خطای رمزگشایی قابل مدیریت باشد
        $raw = $this->getAttributes()['api_key'] ?? null;

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        try {
            $key = Crypt::decryptString($raw);
        } catch (DecryptException) {
            // مثلاً تغییر APP_KEY: کلید قابل استفاده نیست، ولی صفحه نباید خراب شود
            return null;
        }

        return $key !== '' ? $key : null;
    }

    /** آیا کلید قابل استفاده‌ای ثبت شده است؟ */
    public function hasKey(): bool
    {
        return $this->plainKey() !== null;
    }

    /**
     * نمایش ایمن کلید در پنل: فقط ۴ کاراکتر آخر (مثل «••••••••abcd»)؛ کلید کوتاه‌تر از ۸ کاراکتر کلاً پنهان می‌ماند.
     */
    public function maskedKey(): string
    {
        $key = $this->plainKey();

        if ($key === null) {
            return 'ثبت نشده';
        }

        return mb_strlen($key) < 8 ? '••••••••' : '••••••••'.mb_substr($key, -4);
    }
}
