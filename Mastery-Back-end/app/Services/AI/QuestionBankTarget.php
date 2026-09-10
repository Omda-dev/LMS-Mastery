<?php

namespace App\Services\AI;

/**
 * The diploma / module / session inputs the AI Question Bank service's
 * POST /api/question-bank/generate expects, resolved from a canonical Laravel
 * topic. Consumed by the Phase 3 request builder — Phase 2 only produces it.
 */
final class QuestionBankTarget
{
    /**
     * @param  list<string>  $sessionIds  validated sessions_chatbot ids for this
     *                                     module; an empty list means "all sessions
     *                                     of the module" (the service's default).
     */
    public function __construct(
        public readonly string $diplomaId,
        public readonly string $moduleId,
        public readonly string $moduleName,
        public readonly array $sessionIds,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'diploma_id' => $this->diplomaId,
            'module_id' => $this->moduleId,
            'module_name' => $this->moduleName,
            'session_ids' => $this->sessionIds,
        ];
    }
}
