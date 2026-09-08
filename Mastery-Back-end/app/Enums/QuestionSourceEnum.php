<?php

namespace App\Enums;

enum QuestionSourceEnum: string
{
    case HUMAN_AUTHORED = 'human_authored';
    case AI_GENERATED = 'ai_generated';
}
