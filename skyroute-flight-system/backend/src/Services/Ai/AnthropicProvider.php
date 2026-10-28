<?php
declare(strict_types=1);

namespace SkyRoute\Services\Ai;

use RuntimeException;

/** Calls the Messages API with cURL. The key stays on the server and is never logged or returned. */
final class AnthropicProvider implements AiProvider
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly int $timeoutSeconds
    ) {
    }

    public function name(): string
    {
        return 'anthropic';
    }

    public function complete(string $system, array $messages): string
    {
        $payload = json_encode([
            'model' => $this->model,
            'max_tokens' => 500,
            'system' => $system,
            'messages' => $messages,
        ], JSON_THROW_ON_ERROR);

        $ch = curl_init('https://api.anthropic.com/v1/messages');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                'content-type: application/json',
                'x-api-key: ' . $this->apiKey,
                'anthropic-version: 2023-06-01',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 5,
        ]);
        $raw = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);

        if ($raw === false || $status !== 200) {
            // Deliberately vague: the raw body can contain account details.
            error_log('[ai] provider request failed with status ' . $status);
            throw new RuntimeException('The AI assistant is unavailable right now.');
        }
        $data = json_decode((string) $raw, true);
        $text = '';
        foreach (($data['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= $block['text'];
            }
        }
        $text = trim($text);
        if ($text === '') {
            throw new RuntimeException('The AI assistant returned an empty answer.');
        }
        return $text;
    }
}
