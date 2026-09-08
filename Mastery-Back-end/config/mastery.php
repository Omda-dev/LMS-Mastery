<?php

return [
    'mfa_demo' => env('MASTERY_MFA_DEMO', env('APP_ENV', 'production') === 'local'),
    'mfa_demo_code' => env('MASTERY_MFA_DEMO_CODE', '123456'),

    /*
    |--------------------------------------------------------------------------
    | Mastery score weighting
    |--------------------------------------------------------------------------
    | Evidence is combined as a weighted average. Difficulty weight is fixed
    | when the evidence is recorded; recency decays with a half-life (in days)
    | and is re-evaluated on every recalculation from each answer's observed_at.
    */

    'recency_half_life_days' => (int) env('MASTERY_RECENCY_HALF_LIFE_DAYS', 45),

    'difficulty_weights' => [
        'easy' => (float) env('MASTERY_WEIGHT_EASY', 0.8),
        'medium' => (float) env('MASTERY_WEIGHT_MEDIUM', 1.0),
        'hard' => (float) env('MASTERY_WEIGHT_HARD', 1.2),
    ],
];
