<?php

namespace App\Policies;

use App\Models\GradeProposal;
use App\Models\User;
use App\Support\InstructorScopeGuard;

class GradeProposalPolicy
{
    public function __construct(
        private readonly InstructorScopeGuard $scopeGuard,
    ) {
    }

    public function viewAny(User $user): bool
    {
        return $this->scopeGuard->isInstructor($user);
    }

    public function view(User $user, GradeProposal $proposal): bool
    {
        return $this->scopeGuard->canAccessProposal($user, $proposal);
    }

    public function accept(User $user, GradeProposal $proposal): bool
    {
        return $this->view($user, $proposal);
    }

    public function adjust(User $user, GradeProposal $proposal): bool
    {
        return $this->view($user, $proposal);
    }

    public function reject(User $user, GradeProposal $proposal): bool
    {
        return $this->view($user, $proposal);
    }
}
