<?php
declare(strict_types=1);

namespace SkyRoute\Services\Ai;

use SkyRoute\Core\Config;

final class AiProviderFactory
{
    /** Returns null when no provider is configured, which selects the rules-based assistant. */
    public static function make(): ?AiProvider
    {
        $provider = (string) Config::get('ai.provider', 'none');
        $key = (string) Config::get('ai.api_key', '');
        if ($provider === 'anthropic' && strlen($key) >= 20) {
            return new AnthropicProvider($key, (string) Config::get('ai.model'), (int) Config::get('ai.timeout_seconds', 20));
        }
        return null;
    }
}
