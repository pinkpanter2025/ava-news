<?php

namespace App\Services\Ai\Drivers;

/** OpenAI: API رسمی OpenAI */
class OpenAiDriver extends OpenAiCompatibleDriver
{
    public function key(): string
    {
        return 'openai';
    }

    public function label(): string
    {
        return 'OpenAI';
    }

    public function defaultModel(): string
    {
        return 'gpt-4o-mini';
    }

    protected function baseUrl(): string
    {
        return 'https://api.openai.com/v1';
    }
}
