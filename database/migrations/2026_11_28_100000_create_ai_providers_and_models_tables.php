<?php

use App\Models\AiModel;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ارائه‌دهنده‌های سفارشی (سازگار با OpenAI) و فهرست مدل‌های هر ارائه‌دهنده (آماده یا سفارشی).
 * کلید API هیچ‌جای دیتابیس سایت نیست؛ فقط روی سرویس هوش مصنوعی (رمزنگاری‌شده). هدرهای اضافه رمزنگاری‌شده ذخیره می‌شوند.
 * مدل‌های فعلی config (DeepSeek، Gemini، Claude، fake) با firstOrCreate به جدول منتقل می‌شوند (قیمت از config).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_custom_providers', function (Blueprint $table): void {
            $table->id();
            $table->string('slug', 40)->unique();
            $table->string('name', 100);
            $table->string('base_url', 500);
            $table->string('auth_type', 10)->default('bearer');
            $table->string('auth_header', 60)->nullable();
            $table->text('extra_headers')->nullable();
            $table->unsignedSmallInteger('timeout')->default(90);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('ai_models', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 40)->index();
            $table->string('model', 80);
            $table->string('label', 120)->nullable();
            $table->decimal('price_in', 10, 4)->default(0);
            $table->decimal('price_out', 10, 4)->default(0);
            $table->boolean('supports_thinking')->default(false);
            $table->boolean('thinking_enabled')->default(false);
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['provider', 'model']);
        });

        foreach ((array) config('automation.ai.models', []) as $provider => $models) {
            foreach (array_values((array) $models) as $index => $model) {
                $price = (array) config('automation.ai.prices.'.$model, []);
                AiModel::query()->firstOrCreate(['provider' => (string) $provider, 'model' => (string) $model], [
                    'label' => (string) $model,
                    'price_in' => (float) ($price['in'] ?? 0),
                    'price_out' => (float) ($price['out'] ?? 0),
                    'is_default' => $index === 0,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_models');
        Schema::dropIfExists('ai_custom_providers');
    }
};
