<?php

namespace App\Contracts\Repositories;

use App\Models\Question;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface QuestionRepositoryInterface
{
    public function findById(string $id): ?Question;

    public function findWithVersion(string $id, string $versionId): ?Question;

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator;

    public function create(array $data): Question;

    public function update(
        Question $question,
        array $data
    ): Question;
}
