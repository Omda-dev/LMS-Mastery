<?php

namespace App\Repositories;

use App\Contracts\Repositories\CourseSessionRepositoryInterface;
use App\Models\CourseSession;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class CourseSessionRepository implements CourseSessionRepositoryInterface
{
    public function findById(string $id): ?CourseSession
    {
        return CourseSession::query()->find($id);
    }

    public function findAuthorized(
        string $id,
        string $instructorId
    ): ?CourseSession {
        return CourseSession::query()
            ->whereKey($id)
            ->whereHas(
                'instructorScopes',
                fn ($query) => $query->where(
                    'instructor_id',
                    $instructorId
                )
            )
            ->first();
    }

    public function paginateForInstructor(
        string $instructorId,
        int $perPage = 15
    ): LengthAwarePaginator {
        return QueryBuilder::for(
            CourseSession::query()
                ->whereHas(
                    'instructorScopes',
                    fn ($query) => $query->where(
                        'instructor_id',
                        $instructorId
                    )
                )
        )
            ->allowedFilters(
                'course_id',
                'status',
            )
            ->allowedSorts(
                'sequence',
                'start_at',
                'created_at',
            )
            ->allowedIncludes(
                'course',
                'topics',
                'materials',
            )
            ->paginate($perPage);
    }

    public function updateEnrichment(
        CourseSession $session,
        array $data
    ): CourseSession {
        $session->update($data);

        return $session->refresh();
    }
}