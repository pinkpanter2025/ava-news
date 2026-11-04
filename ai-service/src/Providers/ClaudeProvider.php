<?php

declare(strict_types=1);

namespace AvaAi\Providers;

/** Anthropic Claude (Messages API) */
final class ClaudeProvider extends HttpProvider
{
    public function name(): string
    {
        return 'claude';
    }

    protected function keyName(): string
    {
        return 'CLAUDE_API_KEY';
    }

    public function complete(string $system, string $user, string $model, int $maxTokens): array
    {
        $base = rtrim($this->config->get('CLAUDE_BASE_URL', 'https://api.anthropic.com'), '/');

        $data = $this->postJson($base.'/v1/messages', ['x-api-key' => $this->key(), 'anthropic-version' => '2023-06-01'], [
            'model' => $model,
            'max_tokens' => $maxTokens,
            'system' => $system,
            'messages' => [['role' => 'user', 'content' => $user]],
        ]);

        $text = $data['content'][0]['text'] ?? null;
        if (! is_string($text)) {
            throw new ProviderException('پاسخ ارائه‌دهنده ساختار مورد انتظار را ندارد.');
        }

        return ['text' => $text, 'tokens_in' => (int) ($data['usage']['input_tokens'] ?? 0), 'tokens_out' => (int) ($data['usage']['output_tokens'] ?? 0)];
    }
}
