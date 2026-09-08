<?php

namespace App\Policies;

use App\Enums\QuestionStatus;
use App\Enums\RoleEnum;
use App\Models\Question;
use App\Models\User;

class QuestionPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::CONTENT_REVIEWER->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]);
    }

    public function create(User $user): bool
    {
        return $user->can('content.create') && $user->hasAnyRole([
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]);
    }

    public function update(User $user, Question $question): bool
    {
        // Reviewers (content reviewer + academic admin) may correct a question in any state.
        if ($this->isAcademicReviewer($user)) {
            return true;
        }

        if (! in_array($question->status, [QuestionStatus::DRAFT, QuestionStatus::REJECTED], true)) {
            return false;
        }

        return $user->id === $question->created_by
            && $user->hasRole(RoleEnum::INSTRUCTOR->value)
            && $user->can('content.update');
    }

    public function reopen(User $user, Question $question): bool
    {
        return in_array($question->status, [
            QuestionStatus::APPROVED,
            QuestionStatus::REJECTED,
            QuestionStatus::RETIRED,
            QuestionStatus::ARCHIVED,
        ], true) && $this->isAcademicReviewer($user);
    }

    public function submitForReview(User $user, Question $question): bool
    {
        return $this->update($user, $question)
            && in_array($question->status, [QuestionStatus::DRAFT, QuestionStatus::REJECTED], true);
    }

    public function review(User $user, Question $question): bool
    {
        return $question->status === QuestionStatus::IN_REVIEW
            && $this->isAcademicReviewer($user);
    }

    public function approve(User $user, Question $question): bool
    {
        return $this->review($user, $question);
    }

    public function delete(User $user, Question $question): bool
    {
        return $this->isAcademicReviewer($user)
            || ($this->isSystemAdministrator($user) && $user->can('content.delete'));
    }

    private function isAcademicReviewer(User $user): bool
    {
        return $user->hasAnyRole([
            RoleEnum::CONTENT_REVIEWER->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
        ]);
    }

    private function isSystemAdministrator(User $user): bool
    {
        return $user->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
    }
}
