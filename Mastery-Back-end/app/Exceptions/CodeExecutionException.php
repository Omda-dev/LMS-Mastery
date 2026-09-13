<?php

namespace App\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A transport / protocol / configuration failure preventing a code
 * submission from being executed — mirrors QuestionBankServiceException's
 * shape exactly. Always caught by CodeExecutionService and turned into a
 * safe REVIEW_REQUIRED grading outcome; never bubbles up as a 500 to the
 * student and never becomes an awarded-zero.
 */
class CodeExecutionException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function disabled(): self
    {
        return new self('Code execution is currently disabled.', 'disabled');
    }

    public static function unreachable(?Throwable $previous = null): self
    {
        return new self('The code execution service could not be reached.', 'unreachable', $previous);
    }

    public static function timeout(?Throwable $previous = null): self
    {
        return new self('The code execution service took too long to respond.', 'timeout', $previous);
    }

    public static function badResponse(int $upstreamStatus): self
    {
        return new self("The code execution service returned an error (HTTP {$upstreamStatus}).", 'bad_response');
    }

    public static function invalidPayload(): self
    {
        return new self('The code execution service returned an unreadable response.', 'invalid_payload');
    }

    public static function unsupportedLanguage(string $language): self
    {
        return new self("\"{$language}\" is not an allowed execution language.", 'unsupported_language');
    }

    public static function malformedConfig(string $detail): self
    {
        return new self("The code question configuration is incomplete: {$detail}", 'malformed_config');
    }
}
