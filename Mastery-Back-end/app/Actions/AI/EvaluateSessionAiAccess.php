<?php

namespace App\Actions\AI;

use App\Models\CourseSession;
use App\Models\Group;
use App\Models\Student;
use App\Services\LearningPathService;
use Illuminate\Auth\Access\AuthorizationException;

class EvaluateSessionAiAccess
{
    public function __construct(
        private readonly LearningPathService $learningPathService,
    ) {
    }

    public function handle(Student $student, Group $group, CourseSession $session): bool
    {
        if (! $this->learningPathService->canAccessSession($student, $group, $session)) {
            throw new AuthorizationException('Access denied. You cannot use the AI assistant for an unreleased or locked session.');
        }

        return true;
    }
}
