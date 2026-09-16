<?php

namespace App\Contracts\Repositories;

use App\Models\GradeProposal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface GradeProposalRepositoryInterface
{
    public function findById(string $id): ?GradeProposal;

    public function findForAnswer(
        string $attemptAnswerId
    ): ?GradeProposal;

    /** AI-assisted grading idempotency guard — see App\Actions\Grading\CreateGradeProposal. */
    public function hasPendingForAnswer(string $attemptAnswerId): bool;

    public function paginatePending(
        int $perPage = 15,
        ?array $studentIds = null,
    ): LengthAwarePaginator;

    public function create(array $data): GradeProposal;

    public function update(
        GradeProposal $proposal,
        array $data
    ): GradeProposal;
}
