<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised by QuestionBankQuestionMapper when a generated question from the AI
 * Question Bank cannot be represented as a canonical Laravel question.
 *
 * All causes are "skip this one item and carry on" for the Phase 3 importer:
 *   - unsupported_type   : coding (excluded from V1) or a type we do not map
 *   - unknown_difficulty : difficulty outside easy / normal / hard
 *   - unresolvable_answer : an MCQ whose answer cannot be tied to its options
 *   - empty_question     : no question text to review
 */
class QuestionBankMappingException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason,
    ) {
        parent::__construct($message);
    }

    public static function unsupportedType(string $type): self
    {
        return new self("Question Bank type \"{$type}\" is not supported in V1.", 'unsupported_type');
    }

    public static function unknownDifficulty(string $difficulty): self
    {
        return new self("Question Bank difficulty \"{$difficulty}\" is not recognised.", 'unknown_difficulty');
    }

    public static function unresolvableAnswer(string $detail): self
    {
        return new self("Could not map the generated answer: {$detail}", 'unresolvable_answer');
    }

    public static function emptyQuestion(): self
    {
        return new self('Generated question has no question text.', 'empty_question');
    }

    /** Every mapping failure in V1 means "skip this generated item". */
    public function isSkippable(): bool
    {
        return true;
    }
}
