<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A transport / protocol failure talking to the external AI Question Bank
 * service. Carries a safe, frontend-facing message and HTTP status — the
 * underlying FastAPI body / stack trace is logged server-side, never surfaced.
 */
class QuestionBankServiceException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly int $status = 502,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function disabled(): self
    {
        return new self(
            'AI question generation is currently disabled.',
            'disabled',
            503,
        );
    }

    public static function unreachable(?Throwable $previous = null): self
    {
        return new self(
            'The AI Question Bank service could not be reached. Try again shortly.',
            'unreachable',
            503,
            $previous,
        );
    }

    public static function timeout(?Throwable $previous = null): self
    {
        return new self(
            'The AI Question Bank service took too long to respond.',
            'timeout',
            504,
            $previous,
        );
    }

    public static function badResponse(int $upstreamStatus): self
    {
        return new self(
            'The AI Question Bank service returned an error.',
            'bad_response',
            502,
        );
    }

    public static function invalidPayload(): self
    {
        return new self(
            'The AI Question Bank service returned an unreadable response.',
            'invalid_payload',
            502,
        );
    }
}
