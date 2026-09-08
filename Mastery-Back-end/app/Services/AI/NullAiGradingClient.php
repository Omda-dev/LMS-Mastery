<?php

namespace App\Services\AI;

use App\Contracts\AI\AiGradingClientInterface;
use App\Models\AttemptAnswer;

class NullAiGradingClient implements AiGradingClientInterface
{
    public function proposeGrade(AttemptAnswer $answer): ?array
    {
        return null;
    }
}
