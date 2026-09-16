<?php

/*
|--------------------------------------------------------------------------
| AI-assisted grading — external proposal service
|--------------------------------------------------------------------------
|
| Mirrors the shape of config/chatbot.php and config/code_execution.php.
|
| The AI grading service is owned by another team and is NEVER called
| synchronously from the student submission path — see
| App\Jobs\RequestAiGradeProposal. Laravel only ever sends it
| {question_id, student_answer, mark} and treats {question_id, grade,
| max_mark, why} as an unauthoritative PROPOSAL (see
| App\Actions\Grading\CreateGradeProposal) — assessment_form_questions.points
| remains the only authoritative maximum mark, and the AI's own max_mark is
| used for validation only, never persisted as truth.
|
| `enabled` defaults to false, matching every other external-service flag in
| this codebase (chatbot, code_execution, question_bank) — with it off, the
| bound client (App\Services\AI\NullAiGradingClient) always declines, so
| every AI-eligible REVIEW_REQUIRED answer simply stays in the Grading Queue
| exactly as it does today.
|
*/

return [
    'enabled' => env('AI_GRADING_ENABLED', false),

    // Which client implementation to bind. Only 'http' talks to a real,
    // externally-owned service; anything else (including an unrecognised
    // value) safely resolves to the null client — see AppServiceProvider.
    'client' => env('AI_GRADING_CLIENT', 'null'),

    // Base URL of the externally-owned AI grading service. Locally, AI
    // grading is served by the existing Question Bank service (see
    // AI/run_ai.py, which launches it on port 8002) — there is no separate
    // AI grading service/port.
    'base_url' => env('AI_GRADING_BASE_URL', 'http://127.0.0.1:8002'),

    // Path (relative to base_url) the {question_id, student_answer, mark}
    // request is posted to. Locally this is the Question Bank's own
    // ai_answering route (AI/QB/app/api/ai_answering.py, mounted under
    // config.API_V1_STR = "/api" by AI/QB/app/main.py).
    'endpoint' => env('AI_GRADING_ENDPOINT', '/api/question-bank/ai_answering'),

    'api_key' => env('AI_GRADING_API_KEY'),

    // Connection + total request timeout for a single grading proposal call.
    'timeout' => (int) env('AI_GRADING_TIMEOUT', 20),
    'connect_timeout' => (int) env('AI_GRADING_CONNECT_TIMEOUT', 5),
];
