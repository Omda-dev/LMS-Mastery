<?php

/*
|--------------------------------------------------------------------------
| AI Question Bank service
|--------------------------------------------------------------------------
|
| Connection settings for the external AI Question Bank FastAPI service
| (AI/AMIT-LMS-Mastery-Ai-Mastery-question-bank, treated as READ-ONLY).
| Mirrors the shape of config/chatbot.php.
|
| Phase 2 only prepares this configuration. Nothing here calls the service
| yet — the HTTP client and generate endpoint arrive in Phase 3.
|
*/

return [
    // Whether Laravel is allowed to talk to the Question Bank service at all.
    'enabled' => env('QUESTION_BANK_ENABLED', false),

    // Base URL of the running service. The chatbot uses 8001; the Question Bank
    // is expected on 8002 locally.
    'base_url' => env('QUESTION_BANK_BASE_URL', 'http://127.0.0.1:8002'),

    // Generation is a synchronous LLM call and can take a while for large batches.
    'timeout' => (int) env('QUESTION_BANK_TIMEOUT', 300),

    // Per-authenticated-user quota on Question Bank -> "Generate with AI"
    // DIRECT generation only (AiGenerationQuotaService / DirectQuestionGeneration
    // Controller — the assessment-blueprint-driven generation path is unaffected).
    'ai_generation_quota' => [
        'limit' => (int) env('AI_GENERATION_QUOTA_LIMIT', 5),
        'window_seconds' => (int) env('AI_GENERATION_QUOTA_WINDOW_SECONDS', 60),
    ],
];
