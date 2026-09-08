<?php

namespace App\Contracts\Repositories;

use App\Models\MasteryGroup;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

interface MasteryGroupRepositoryInterface
{
    public function findById(string $id): ?MasteryGroup;

    public function findAuthorized(
        string $id,
        string $instructorId
    ): ?MasteryGroup;

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator;

    public function getActiveSmartGroups(): iterable;

    public function create(array $data): MasteryGroup;

    public function update(
        MasteryGroup $group,
        array $data
    ): MasteryGroup;
}
