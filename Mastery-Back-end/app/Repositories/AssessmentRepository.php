<?php

namespace App\Repositories;

use App\Contracts\Repositories\AssessmentRepositoryInterface;
use App\Models\Assessment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class AssessmentRepository implements AssessmentRepositoryInterface
{
    public function findById(string $id): ?Assessment
    {
        return Assessment::query()
            ->find($id);
    }

    public function findForInstructor(
        string $id,
        string $instructorId
    ): ?Assessment {
        return Assessment::query()
            ->whereKey($id)
            ->whereHas(
                'createdBy',
                fn ($query) => $query->whereKey($instructorId)
            )
            ->first();
    }

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return QueryBuilder::for(Assessment::class)
            ->allowedFilters(
                'status',
                'type',
            )
            ->allowedSorts(
                'created_at',
                'updated_at',
            )
            ->allowedIncludes(
                'blueprint',
                'audiences',
                'forms',
                'assemblyRuns',
            )
            ->paginate($perPage);
    }

    public function create(array $data): Assessment
    {
        return Assessment::query()->create($data);
    }

    public function update(
        Assessment $assessment,
        array $data
    ): Assessment {
        $assessment->update($data);

        return $assessment->refresh();
    }
}