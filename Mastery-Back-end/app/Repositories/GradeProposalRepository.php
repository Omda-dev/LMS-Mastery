<?php

namespace App\Repositories;

use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Models\GradeProposal;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class GradeProposalRepository implements GradeProposalRepositoryInterface
{
    public function findById(string $id): ?GradeProposal
    {
        return GradeProposal::query()->find($id);
    }

    public function findForAnswer(
        string $attemptAnswerId
    ): ?GradeProposal {
        return GradeProposal::query()
            ->where('attempt_answer_id', $attemptAnswerId)
            ->latest()
            ->first();
    }

    public function hasPendingForAnswer(
        string $attemptAnswerId
    ): bool {
        return GradeProposal::query()
            ->where('attempt_answer_id', $attemptAnswerId)
            ->where('status', 'pending')
            ->exists();
    }

    public function paginatePending(
        int $perPage = 15,
        ?array $studentIds = null,
    ): LengthAwarePaginator {
        $query = GradeProposal::query()
            ->with([
                'answer.attempt.student.user',
                'answer.attempt.assessment',
                'answer.assessmentFormQuestion',
            ])
            ->where('status', 'pending');

        if ($studentIds !== null) {
            $query->whereHas(
                'answer.attempt',
                fn ($attempt) => $attempt->whereIn('student_id', $studentIds)
            );
        }

        return QueryBuilder::for($query)
            ->allowedFilters(
                'model_version',
            )
            ->allowedSorts(
                'created_at',
                'confidence',
            )
            ->allowedIncludes(
                'answer',
                'decisions',
            )
            ->paginate($perPage);
    }

    public function create(array $data): GradeProposal
    {
        return GradeProposal::query()->create($data);
    }

    public function update(
        GradeProposal $proposal,
        array $data
    ): GradeProposal {
        $proposal->update($data);

        return $proposal->refresh();
    }
}
