<?php

namespace Database\Seeders;

use App\Models\AiProvider;
use Illuminate\Database\Seeder;

/**
 * ارائه‌دهنده‌ی پیش‌فرض پروژه: DeepSeek (بدون کلید و غیرفعال).
 * مدل «deepseek-flash» مدل گفتگوی استاندارد فعلی طبق مستندات رسمی DeepSeek است (api-docs.deepseek.com).
 * فقط اگر هنوز ارائه‌دهنده‌ی پیش‌فرضی نیست پیش‌فرض می‌شود؛ تغییر دستی مدیر کل بازنویسی نمی‌شود.
 */
class AiProviderSeeder extends Seeder
{
    public function run(): void
    {
        AiProvider::firstOrCreate(['driver' => 'deepseek', 'name' => 'DeepSeek'], [
            'model' => 'deepseek-flash',
            'api_key' => null,
            'is_active' => false,
            'is_default' => ! AiProvider::query()->where('is_default', true)->exists(),
        ]);
    }
}
