<?php
declare(strict_types=1);

namespace SkyRoute\Services\Ai;

/** Provider-independent text completion. Implementations must never expose API keys or raw provider errors to callers. */
interface AiProvider
{
    public function name(): string;

    /** @param array<int, array{role:string, content:string}> $messages Alternating user and assistant turns, ending with user. */
    public function complete(string $system, array $messages): string;
}
