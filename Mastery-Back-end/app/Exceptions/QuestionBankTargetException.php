<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised by DiplomaSlugResolver / QuestionBankTargetResolver when a canonical
 * Laravel academic identifier cannot be resolved to the diploma / module /
 * session inputs the AI Question Bank service expects.
 *
 * Phase 3 callers catch this to skip a blueprint row and report why, rather
 * than sending the service an unusable request.
 */
class QuestionBankTargetException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly string $reason = 'unresolvable',
    ) {
        parent::__construct($message);
    }

    public static function noDiplomaNode(string $topicId): self
    {
        return new self(
            "Topic {$topicId} is not linked to a diploma academic node.",
            'no_diploma_node',
        );
    }

    public static function noModule(string $diplomaSlug, string $topicName): self
    {
        return new self(
            "No ingested AI module matches topic \"{$topicName}\" under diploma \"{$diplomaSlug}\".",
            'no_module',
        );
    }

    public static function moduleMismatch(string $topicName, string $detail): self
    {
        return new self(
            "Topic \"{$topicName}\" cannot be tied to a single AI module: {$detail}.",
            'module_mismatch',
        );
    }

    public static function ambiguousModule(string $topicName, int $count): self
    {
        return new self(
            "Topic \"{$topicName}\" matches {$count} AI modules by name and no module id disambiguates it.",
            'ambiguous_module',
        );
    }

    public static function sessionsOutsideModule(string $moduleId, array $sessionIds): self
    {
        return new self(
            "Requested sessions [".implode(', ', $sessionIds)."] do not belong to module {$moduleId}.",
            'sessions_outside_module',
        );
    }
}
