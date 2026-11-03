<?php

namespace App\Services\Ai\Drivers;

/** DeepSeek: API سازگار با OpenAI؛ مدل گفتگوی استاندارد طبق مستندات رسمی DeepSeek */
class DeepSeekDriver extends OpenAiCompatibleDriver
{
    public function key(): string
    {
        return 'deepseek';
    }

    public function label(): string
    {
        return 'DeepSeek';
    }

    public function defaultModel(): string
    {
        return 'deepseek-flash';
    }

    protected function baseUrl(): string
    {
        return 'https://api.deepseek.com';
    }
}
