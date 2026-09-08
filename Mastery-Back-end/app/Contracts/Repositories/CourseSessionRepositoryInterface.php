<?php

namespace App\Contracts\Repositories;

use App\Models\CourseSession;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface CourseSessionRepositoryInterface
{
    public function findById(string $id): ?CourseSession;

    public function findAuthorized(
        string $id,
        string $instructorId
    ): ?CourseSession;

    public function paginateForInstructor(
        string $instructorId,
        int $perPage = 15
    ): LengthAwarePaginator;

    public function updateEnrichment(
        CourseSession $session,
        array $data
    ): CourseSession;
}