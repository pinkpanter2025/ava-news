<?php

namespace App\Services\Ai;

use App\Services\Ai\Contracts\AiDriver;
use ReflectionClass;

/**
 * فهرست درایورهای هوش مصنوعی؛ خودکار از پوشه‌ی app/Services/Ai/Drivers پیدا می‌شوند.
 * چرا اسکن پوشه: افزودن ارائه‌دهنده‌ی جدید «فقط یک کلاس» باشد و ثبت دستی (config، provider) لازم نشود.
 */
class AiDriverRegistry
{
    /** @var array<string, AiDriver>|null کش درون‌حافظه‌ای در همین درخواست */
    private ?array $drivers = null;

    /**
     * @return array<string, AiDriver> کلید درایور => درایور
     */
    public function all(): array
    {
        if ($this->drivers !== null) {
            return $this->drivers;
        }

        $drivers = [];
        foreach (glob(__DIR__.'/Drivers/*Driver.php') ?: [] as $file) {
            $class = __NAMESPACE__.'\\Drivers\\'.basename($file, '.php');

            if (! class_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);
            if ($reflection->isAbstract() || ! $reflection->implementsInterface(AiDriver::class)) {
                continue;
            }

            /** @var AiDriver $driver */
            $driver = $reflection->newInstance();
            $drivers[$driver->key()] = $driver;
        }

        ksort($drivers);

        return $this->drivers = $drivers;
    }

    public function find(string $key): ?AiDriver
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * گزینه‌های انتخاب در فرم (کلید => نام نمایشی).
     *
     * @return array<string, string>
     */
    public function options(): array
    {
        return array_map(fn (AiDriver $driver): string => $driver->label(), $this->all());
    }
}
