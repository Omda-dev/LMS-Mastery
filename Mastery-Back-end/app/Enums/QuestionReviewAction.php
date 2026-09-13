<?php

namespace App\Enums;

enum QuestionReviewAction: string
{
    case SUBMITTED = 'submitted';
    case APPROVED = 'approved';
    case REJECTED = 'rejected';
    case CHANGES_REQUESTED = 'changes_requested';
    // Phase QB-UX-1/2: durable retirement history (QuestionAuditLogger).
    case RETIRED = 'retired';
    // Integration-audit Step 10: durable reopen history (QuestionAuditLogger).
    case REOPENED = 'reopened';
    // Generation-acceptance workflow: the generating Instructor/Academic
    // accepted their own AI-generated draft (draft -> in_review) via
    // QuestionController::acceptGenerated() — deliberately NOT `approved`,
    // which stays reserved for real Academic/Reviewer governance
    // (QuestionReviewController::decide()). See that controller's docblock.
    case GENERATION_ACCEPTED = 'generation_accepted';
    // An AI-sourced question's content was edited through the existing
    // canonical update endpoint (QuestionController::update()) — written
    // regardless of which legitimate UI path reached it (generation modal,
    // Question Bank table, or Question Review), so AI edits use one
    // consistent tracking mechanism. from_status/to_status are always equal
    // — update() never changes status.
    case AI_GENERATED_QUESTION_EDITED = 'ai_generated_question_edited';

    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}