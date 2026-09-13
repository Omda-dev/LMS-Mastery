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
        // Phase QB-UX-1/2, product decision 3: reopening FROM retired is
        // narrowed to Academic Administrator only. Every other reopenable
        // status (approved/rejected/archived) keeps its existing, unchanged
        // governance (Content Reviewer or Academic Administrator).
        if ($question->status === QuestionStatus::RETIRED) {
            return $this->isAcademicAdministrator($user) && $user->can('question.retire');
        }

        return in_array($question->status, [
            QuestionStatus::APPROVED,
            QuestionStatus::REJECTED,
            QuestionStatus::ARCHIVED,
        ], true) && $this->isAcademicReviewer($user);
    }

    /**
     * Phase QB-UX-1/2: retire a single question. Academic Administrator only
     * — never Instructor, Content Reviewer, or System Administrator, and
     * never a blanket admin bypass. No status restriction (mirrors the
     * existing, unrestricted `delete` ability this replaces for Question
     * Bank's user-facing "delete"), except that an already-retired question
     * is rejected explicitly by the controller, not silently no-opped.
     */
    public function retire(User $user, Question $question): bool
    {
        return $this->isAcademicAdministrator($user) && $user->can('question.retire');
    }

    /**
     * Phase QB-UX-1/2: bulk retire. Same capability as single retire, at the
     * class level (no specific question to inspect yet).
     */
    public function retireAny(User $user): bool
    {
        return $this->isAcademicAdministrator($user) && $user->can('question.retire');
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

    /**
     * Integration-audit Step 8: bulk approve/reject. Same capability as
     * single review, at the class level (no specific question to inspect
     * yet — the controller re-checks each row's actual status is
     * IN_REVIEW before mutating it, exactly like retireAny()/bulkRetire()
     * already do for retire).
     */
    public function reviewAny(User $user): bool
    {
        return $this->isAcademicReviewer($user);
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

    private function isAcademicAdministrator(User $user): bool
    {
        return $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value);
    }

    private function isSystemAdministrator(User $user): bool
    {
        return $user->hasRole(RoleEnum::SYSTEM_ADMINISTRATOR->value);
    }
}
