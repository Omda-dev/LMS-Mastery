<?php

return [
    'enabled' => env('DAILY_PLAN_AI_ENABLED', false),
    'base_url' => env('DAILY_PLAN_AI_BASE_URL', 'http://127.0.0.1:8003'),
    'timeout' => (int) env('DAILY_PLAN_AI_TIMEOUT', 30),
    'default_daily_minutes' => 120,
    'max_daily_minutes' => 720,
];
