<?php

return [
    'enabled' => env('CHATBOT_ENABLED', false),
    'base_url' => env('CHATBOT_BASE_URL', 'http://127.0.0.1:8001'),
    'model' => env('CHATBOT_MODEL'),
    'embedding_model' => env('CHATBOT_EMBEDDING_MODEL'),
    'timeout' => (int) env('CHATBOT_TIMEOUT', 180),
    'max_tokens' => env('CHATBOT_MAX_TOKENS'),
    'max_retries' => (int) env('CHATBOT_MAX_RETRIES', 1),
    'safe_refusal_message' => 'The assistant is temporarily unavailable or no permitted source material is available for this question.',
];
