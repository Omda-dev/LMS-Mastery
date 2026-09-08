<?php

namespace App\Repositories;

use App\Contracts\Repositories\QuestionRepositoryInterface;
use App\Models\Question;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Spatie\QueryBuilder\QueryBuilder;

class QuestionRepository implements QuestionRepositoryInterface
{
    public function findById(string $id): ?Question
    {
        return Question::query()->find($id);
    }

    public function findWithVersion(
        string $id,
        string $versionId
    ): ?Question {
        return Question::query()
            ->whereKey($id)
            ->whereHas(
                'versions',
                fn ($query) => $query->whereKey($versionId)
            )
            ->first();
    }

    public function paginate(
        array $filters = [],
        int $perPage = 15
    ): LengthAwarePaginator {
        return QueryBuilder::for(Question::class)
            ->allowedFilters(
                'status',
                'type',
                'topic_id',
                'difficulty',
            )
            ->allowedSorts(
                'created_at',
                'updated_at',
            )
            ->allowedIncludes(
                'versions',
                'options',
                'reviews',
                'exposures',
            )
            ->paginate($perPage);
    }

    public function create(array $data): Question
    {
        return Question::query()->create($data);
    }

    public function update(
        Question $question,
        array $data
    ): Question {
        $question->update($data);

        return $question->refresh();
    }
}