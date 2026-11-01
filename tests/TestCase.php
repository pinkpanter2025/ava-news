<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * تنها دیتابیسی که تست‌ها اجازه دارند به آن وصل شوند.
     */
    private const TESTING_DATABASE = 'ava_news_testing';

    /**
     * محافظ داده: تست‌ها (مثل RefreshDatabase) جدول‌ها را پاک می‌کنند،
     * پس اگر به‌اشتباه به دیتابیس اصلی وصل شوند باید قبل از هر کاری متوقف شوند.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $database = $this->app['db']->connection()->getDatabaseName();

        if ($database !== self::TESTING_DATABASE) {
            // اتصال را می‌بندیم تا هیچ کوئری دیگری روی دیتابیس اشتباه اجرا نشود
            $this->app['db']->disconnect();

            throw new \RuntimeException(
                "توقف اضطراری: تست‌ها به دیتابیس [{$database}] وصل شده‌اند؛ فقط ".self::TESTING_DATABASE.' مجاز است.'
            );
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
