<?php

namespace App\Services\Ai\Drivers;

/** Google Gemini: لایه‌ی سازگار با OpenAI در Gemini API */
class GeminiDriver extends OpenAiCompatibleDriver
{
    public function key(): string
    {
        return 'gemini';
    }

    public function label(): string
    {
        return 'Google Gemini';
    }

    public function defaultModel(): string
    {
        return 'gemini-2.5-flash';
    }

    protected function baseUrl(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/openai';
    }
}
