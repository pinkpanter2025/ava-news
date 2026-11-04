<?php

declare(strict_types=1);

namespace AvaAi\Providers;

/** DeepSeek (سازگار با OpenAI chat completions) */
final class DeepSeekProvider extends HttpProvider
{
    public function name(): string
    {
        return 'deepseek';
    }

    protected function keyName(): string
    {
        return 'DEEPSEEK_API_KEY';
    }

    public function complete(string $system, string $user, string $model, int $maxTokens): array
    {
        $base = rtrim($this->config->get('DEEPSEEK_BASE_URL', 'https://api.deepseek.com'), '/');

        $data = $this->postJson($base.'/chat/completions', ['Authorization' => 'Bearer '.$this->key()], [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'response_format' => ['type' => 'json_object'],
            'messages' => [['role' => 'system', 'content' => $system], ['role' => 'user', 'content' => $user]],
        ]);

        $text = $data['choices'][0]['message']['content'] ?? null;
        if (! is_string($text)) {
            throw new ProviderException('پاسخ ارائه‌دهنده ساختار مورد انتظار را ندارد.');
        }

        return ['text' => $text, 'tokens_in' => (int) ($data['usage']['prompt_tokens'] ?? 0), 'tokens_out' => (int) ($data['usage']['completion_tokens'] ?? 0)];
    }
}
