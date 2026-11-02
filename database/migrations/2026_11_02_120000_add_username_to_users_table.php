<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * نام کاربری برای ورود پنل (کنار ایمیل).
 *
 * - nullable: کاربران فعلی هنوز نام کاربری ندارند و با ava:set-username بعداً تنظیم می‌شود.
 * - unique: هم یکتایی را تضمین می‌کند و هم ایندکس جست‌وجوی ورود است (ایندکس جدا لازم نیست).
 *   MySQL چند مقدار NULL را در ایندکس unique مجاز می‌داند، پس کاربران بدون نام کاربری مشکلی ندارند.
 * - طول ۳۰: همان سقف قاعده اعتبارسنجی در مدل User.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('username', 30)->nullable()->unique()->after('name');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique(['username']);
            $table->dropColumn('username');
        });
    }
};
