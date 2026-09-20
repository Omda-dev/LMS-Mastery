<?php

namespace App\Support;

use App\Models\User;

/**
 * Identity and token metadata for the machine account the external AI service
 * uses when it proposes Smart Groups over the API.
 */
class AiServiceAccount
{
    public const EMAIL = 'ai-service@system.local';

    public const NAME = 'AI Service';

    public const TOKEN_NAME = 'ai-service';

    public const ABILITY_PROPOSE_SMART_GROUP = 'smart-group:propose';

    public const ABILITY_SUBMIT_PRACTICE_EXAM = 'practice-exam:submit';

    public const ABILITY_SUBMIT_DAILY_PLAN = 'daily-plan:submit';

    public static function user(): ?User
    {
        return User::query()->where('email', self::EMAIL)->first();
    }

    public static function userOrFail(): User
    {
        return User::query()->where('email', self::EMAIL)->firstOrFail();
    }
}
