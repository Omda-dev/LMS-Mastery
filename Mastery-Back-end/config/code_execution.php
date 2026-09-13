<?php

/*
|--------------------------------------------------------------------------
| Code Question V2 — execution sandbox
|--------------------------------------------------------------------------
|
| Mirrors the shape of config/question_bank.php and config/chatbot.php.
|
| SECURITY: student code must NEVER execute inside this PHP process. This
| config only ever wires Laravel to talk to an EXTERNAL, already-isolated
| execution provider over HTTP (e.g. a self-hosted Judge0 instance running
| in its own sandboxed/containerized environment). Nothing in this
| repository installs, starts, or manages that infrastructure.
|
| This development environment has no Docker/Judge0 available (confirmed
| during the Code V2 audit), so `enabled` defaults to false and every code
| submission safely degrades to REVIEW_REQUIRED (manual grading) via
| NullCodeExecutionProvider — never a silent zero, never local shell
| execution. Set CODE_EXECUTION_ENABLED=true and point CODE_EXECUTION_BASE_URL
| at a real, separately-deployed, properly-isolated execution service to
| turn on automated grading.
|
*/

return [
    // Whether Laravel is allowed to call an external execution provider at
    // all. False (the default) means every code submission is routed to
    // manual review — see NullCodeExecutionProvider.
    'enabled' => env('CODE_EXECUTION_ENABLED', false),

    // Which provider implementation to bind. Only 'judge0' talks to a real
    // network service; anything else (including an unrecognised value)
    // safely resolves to the null provider.
    'provider' => env('CODE_EXECUTION_PROVIDER', 'null'),

    // Base URL of the external, already-sandboxed execution service
    // (e.g. a self-hosted Judge0 CE deployment). Never installed by this
    // codebase.
    'base_url' => env('CODE_EXECUTION_BASE_URL', 'http://127.0.0.1:2358'),

    'api_key' => env('CODE_EXECUTION_API_KEY'),

    // Connection + total request timeout for a single test-case execution.
    'timeout' => (int) env('CODE_EXECUTION_TIMEOUT', 15),

    // Per-run limits requested from the provider. The provider is trusted to
    // actually enforce these (see CodeExecutionService's docblock on what is
    // and isn't a guarantee this codebase can make).
    'default_timeout_ms' => (int) env('CODE_EXECUTION_DEFAULT_TIMEOUT_MS', 5000),
    'max_timeout_ms' => (int) env('CODE_EXECUTION_MAX_TIMEOUT_MS', 10000),
    'default_memory_limit_mb' => (int) env('CODE_EXECUTION_DEFAULT_MEMORY_MB', 256),
    'max_memory_limit_mb' => (int) env('CODE_EXECUTION_MAX_MEMORY_MB', 512),

    // Truncate any single stdout/stderr stream from the provider to this many
    // bytes before it is ever stored or displayed — an infrastructure-level
    // guard against a runaway program flooding storage/UI, independent of
    // whatever output limit the provider itself enforces.
    'max_output_bytes' => (int) env('CODE_EXECUTION_MAX_OUTPUT_BYTES', 8192),

    // Explicit language allowlist. A code question configured with a language
    // outside this list is never executed — it is routed to REVIEW_REQUIRED
    // instead, regardless of provider availability. Maps our canonical
    // language key to the provider's own identifier (Judge0 language_id).
    'languages' => [
        'python' => ['label' => 'Python 3', 'judge0_language_id' => 71],
        'javascript' => ['label' => 'JavaScript (Node.js)', 'judge0_language_id' => 63],
        'php' => ['label' => 'PHP', 'judge0_language_id' => 68],
    ],
];
