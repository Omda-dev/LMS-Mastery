<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Thrown by AiGenerationQuotaService::reserve() when a Question Bank direct
 * AI-generation request would push a user's 60-second quota window over its
 * 5-question limit — either because the window is already exhausted, or
 * because this single request alone asks for more than what remains in it.
 * Carries everything DirectQuestionGenerationController needs to build the
 * 429 response's `quota` payload (see the product spec: limit/used/remaining/
 * reset_in_seconds) without the controller reaching back into the cache itself.
 */
class AiGenerationQuotaExceededException extends RuntimeException
{
    public function __construct(
        public readonly int $limit,
        public readonly int $used,
        public readonly int $remaining,
        public readonly int $resetInSeconds,
    ) {
        parent::__construct($this->buildMessage());
    }

    private function buildMessage(): string
    {
        if ($this->remaining <= 0) {
            return "AI generation limit reached. Try again in {$this->resetInSeconds} seconds.";
        }

        $plural = $this->remaining === 1 ? '' : 's';

        return "You can generate only {$this->remaining} more AI question{$plural} in the current window.";
    }

    /** @return array{limit: int, used: int, remaining: int, reset_in_seconds: int} */
    public function toArray(): array
    {
        return [
            'limit' => $this->limit,
            'used' => $this->used,
            'remaining' => $this->remaining,
            'reset_in_seconds' => $this->resetInSeconds,
        ];
    }
}
