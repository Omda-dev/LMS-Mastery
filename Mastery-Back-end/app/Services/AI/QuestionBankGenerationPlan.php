<?php

namespace App\Services\AI;

use App\Models\AcademicNode;
use App\Models\Topic;

/**
 * The outcome of turning an assessment blueprint into an AI Question Bank
 * generation request: the exact payload to send, plus the map needed to route
 * each generated question back to the Laravel topic it belongs to.
 */
final class QuestionBankGenerationPlan
{
    /**
     * @param  array<string, mixed>  $payload  DirectGenerationRequest body
     * @param  array<string, Topic>  $rowTargets  AI module_id (string) => Topic
     */
    public function __construct(
        public readonly AcademicNode $diploma,
        public readonly array $payload,
        public readonly array $rowTargets,
        public readonly int $totalRequested,
    ) {
    }
}
