<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * The assessment / blueprint cannot be turned into a valid AI Question Bank
 * generation request (or nothing usable came back). Always a 422-style,
 * user-actionable problem — never a service transport failure.
 */
class QuestionBankGenerationException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $details  structured context for the frontend
     */
    public function __construct(
        string $message,
        public readonly string $reason,
        public readonly array $details = [],
    ) {
        parent::__construct($message);
    }

    public static function notGraded(): self
    {
        return new self('Only graded assessments can generate questions from the AI Question Bank.', 'not_graded');
    }

    public static function incompleteBlueprint(array $reasons): self
    {
        return new self(
            'Save a complete blueprint before generating questions.',
            'incomplete_blueprint',
            ['blueprint' => $reasons],
        );
    }

    public static function mixedDiplomas(): self
    {
        return new self(
            // Phase QB-UX-3: shared by the assessment-blueprint path and the
            // direct multi-topic path, so the wording stays neutral to both.
            'The selected topics span more than one diploma. Generate per diploma.',
            'mixed_diplomas',
        );
    }

    /** @param  list<string>  $types */
    public static function unsupportedTypes(array $types): self
    {
        return new self(
            'The AI Question Bank can generate Single/Multiple Choice, True/False and Open Response questions only. '
            .'Remove the other types from the blueprint or author them manually: '.implode(', ', $types).'.',
            'unsupported_types',
            ['types' => array_values($types)],
        );
    }

    /** @param  list<array<string, mixed>>  $rows */
    public static function topicResolutionFailed(array $rows): self
    {
        return new self(
            'Some blueprint topics could not be matched to ingested AI course modules.',
            'topic_resolution_failed',
            ['rows' => $rows],
        );
    }

    /** @param  list<string>  $topicIds */
    public static function duplicateModule(string $moduleId, array $topicIds): self
    {
        return new self(
            "More than one blueprint topic resolves to AI module {$moduleId}. Split them or author those questions manually.",
            'duplicate_module',
            ['module_id' => $moduleId, 'topic_ids' => array_values($topicIds)],
        );
    }

    public static function nothingImported(array $counts, array $skipped): self
    {
        return new self(
            'The AI Question Bank returned no questions that could be imported.',
            'nothing_imported',
            ['counts' => $counts, 'skipped' => $skipped],
        );
    }
}
