<?php

namespace App\Repositories;

use App\Contracts\Repositories\MasteryGroupRepositoryInterface;
use App\Models\MasteryGroup;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class MasteryGroupRepository implements MasteryGroupRepositoryInterface
{
    public function findById(string $id): ?MasteryGroup
    {
        return MasteryGroup::query()->find($id);
    }

    public function findAuthorized(
        string $id,
        string $instructorId
    ): ?MasteryGroup {
        return MasteryGroup::query()
            ->whereKey($id)
            ->whereHas(
                'createdBy',
                fn($query) => $query->whereKey($instructorId)
            )
            ->first();
    }

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return QueryBuilder::for(MasteryGroup::class)
            ->allowedFilters(
                'type',
                'name',
            )
            ->allowedSorts(
                'name',
                'created_at',
                'updated_at',
            )
            ->allowedIncludes(
                'members',
                'smartGroupRules',
                'smartGroupEvaluations',
                'smartGroupMemberships',
            )
            ->paginate($perPage);
    }

    public function getActiveSmartGroups(): iterable
    {
        return MasteryGroup::query()
            ->where('type', 'smart')
            ->where('status', \App\Enums\GroupStatus::ACTIVE->value)
            ->get();
    }

    public function create(array $data): MasteryGroup
    {
        return MasteryGroup::query()->create($data);
    }

    public function update(
        MasteryGroup $group,
        array $data
    ): MasteryGroup {
        $group->update($data);

        return $group->refresh();
    }
}
