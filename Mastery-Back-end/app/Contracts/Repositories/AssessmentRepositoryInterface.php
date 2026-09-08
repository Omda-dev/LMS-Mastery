<?php

namespace App\Contracts\Repositories;

use App\Models\Assessment;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AssessmentRepositoryInterface
{
    public function findById(string $id): ?Assessment;

    public function findForInstructor(
        string $id,
        string $instructorId
    ): ?Assessment;

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator;

    public function create(array $data): Assessment;

    public function update(
        Assessment $assessment,
        array $data
    ): Assessment;
}