<?php

namespace App\Contracts\Repositories;

use App\Models\Attempt;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface AttemptRepositoryInterface
{
    public function findById(string $id): ?Attempt;

    public function findForStudent(
        string $id,
        string $studentId
    ): ?Attempt;

    public function findActiveForStudent(
        string $assessmentId,
        string $studentId
    ): ?Attempt;

    public function getWithAnswers(string $id): ?Attempt;

    public function paginateForStudent(
        string $studentId,
        int $perPage = 15
    ): LengthAwarePaginator;

    public function create(array $data): Attempt;

    public function update(
        Attempt $attempt,
        array $data
    ): Attempt;
}