<?php

return [
    'enabled' => env('SMART_GROUP_AI_ENABLED', true),
    'base_url' => env('SMART_GROUP_AI_BASE_URL', 'http://127.0.0.1:8003'),
    'timeout' => (int) env('SMART_GROUP_AI_TIMEOUT', 45),
];
