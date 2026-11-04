<?php

declare(strict_types=1);

namespace AvaAi\Providers;

/** Google Gemini (generateContent)؛ کلید در هدر می‌رود نه در آدرس تا در لاگ‌ها نیاید */
final class GeminiProvider extends HttpProvider
{
    public function name(): string
    {
        return 'gemini';
    }

    protected function keyName(): string
    {
        return 'GEMINI_API_KEY';
    }

    public function complete(string $system, string $user, string $model, int $maxTokens): array
    {
        $base = rtrim($this->config->get('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com'), '/');
        // نام مدل فقط حروف، عدد، نقطه و خط تیره (جلوگیری از دستکاری آدرس)
        $safeModel = preg_replace('/[^A-Za-z0-9._-]/', '', $model);

        $data = $this->postJson($base.'/v1beta/models/'.$safeModel.':generateContent', ['x-goog-api-key' => $this->key()], [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'generationConfig' => ['maxOutputTokens' => $maxTokens, 'responseMimeType' => 'application/json'],
        ]);

        $text = $data['candidates'][0]['content']['parts'][0]['text'] ?? null;
        if (! is_string($text)) {
            throw new ProviderException('پاسخ ارائه‌دهنده ساختار مورد انتظار را ندارد.');
        }

        return ['text' => $text, 'tokens_in' => (int) ($data['usageMetadata']['promptTokenCount'] ?? 0), 'tokens_out' => (int) ($data['usageMetadata']['candidatesTokenCount'] ?? 0)];
    }
}
