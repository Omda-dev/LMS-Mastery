<?php

namespace App\Repositories;

use App\Contracts\Repositories\AttemptRepositoryInterface;
use App\Models\Attempt;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class AttemptRepository implements AttemptRepositoryInterface
{
    public function findById(string $id): ?Attempt
    {
        return Attempt::query()->find($id);
    }

    public function findForStudent(
        string $id,
        string $studentId
    ): ?Attempt {
        return Attempt::query()
            ->whereKey($id)
            ->where('student_id', $studentId)
            ->first();
    }

    public function findActiveForStudent(
        string $assessmentId,
        string $studentId
    ): ?Attempt {
        return Attempt::query()
            ->where('assessment_id', $assessmentId)
            ->where('student_id', $studentId)
            ->where('state', \App\Enums\AttemptState::IN_PROGRESS->value)
            ->latest('created_at')
            ->first();
    }

    public function getWithAnswers(string $id): ?Attempt
    {
        return Attempt::query()
            ->with([
                'answers',
            ])
            ->find($id);
    }

    public function paginateForStudent(
        string $studentId,
        int $perPage = 15
    ): LengthAwarePaginator {
        return QueryBuilder::for(
            Attempt::query()
                ->where('student_id', $studentId)
        )
            ->allowedFilters(
                'assessment_id',
                'state',
            )
            ->allowedSorts(
                'created_at',
                'submitted_at',
            )
            ->allowedIncludes(
                'assessment',
                'answers',
            )
            ->paginate($perPage);
    }

    public function create(array $data): Attempt
    {
        return Attempt::query()->create($data);
    }

    public function update(
        Attempt $attempt,
        array $data
    ): Attempt {
        $attempt->update($data);

        return $attempt->refresh();
    }
}