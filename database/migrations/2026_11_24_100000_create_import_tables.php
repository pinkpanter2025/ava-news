<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * جدول‌های ورود داده از بکاپ (دستور ava:import-sqlite).
 *
 * چرا جدول نگاشت جدا: شناسه‌ی منبع (متنی) با شناسه‌ی مقصد جفت می‌شود تا اجرای دوباره چیزی را تکرار نکند و
 * «ava:import-rollback» فقط چیزهایی را پاک کند که همان ورود ساخته است (created=true)؛ دسته و برچسبِ هم‌نام که از قبل بودند
 * فقط نگاشت می‌شوند و هرگز پاک نمی‌شوند. هیچ ستونی به جدول‌های محتوا اضافه نشده است.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->string('file_name', 191);
            $table->string('file_hash', 64);
            $table->string('status', 20)->default('running');
            $table->json('options')->nullable();
            $table->json('report')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('rolled_back_at')->nullable();
            $table->timestamps();
        });

        Schema::create('import_map', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('import_batches')->cascadeOnDelete();
            $table->string('entity', 30);
            $table->string('source_key', 191);
            $table->unsignedBigInteger('target_id');
            // true = این ورود ساخته است (قابل برگرداندن)؛ false = موجود بود و فقط نگاشت شد
            $table->boolean('created')->default(true);
            $table->timestamps();

            $table->unique(['entity', 'source_key']);
            $table->index(['batch_id', 'entity']);
            $table->index(['entity', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_map');
        Schema::dropIfExists('import_batches');
    }
};
