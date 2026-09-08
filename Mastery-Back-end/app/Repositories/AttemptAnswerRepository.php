<?php

namespace App\Repositories;

use App\Contracts\Repositories\AttemptAnswerRepositoryInterface;
use App\Models\AttemptAnswer;

class AttemptAnswerRepository implements AttemptAnswerRepositoryInterface
{
    public function findForAttempt(
        string $attemptId,
        string $itemId
    ): ?AttemptAnswer {
        return AttemptAnswer::query()
            ->where('attempt_id', $attemptId)
            ->where(function ($query) use ($itemId): void {
                $query->where('form_item_id', $itemId)
                    ->orWhere('assessment_form_question_id', $itemId);
            })
            ->first();
    }

    public function create(array $data): AttemptAnswer
    {
        return AttemptAnswer::query()->create($data);
    }

    public function update(
        AttemptAnswer $answer,
        array $data
    ): AttemptAnswer {
        $answer->update($data);

        return $answer->refresh();
    }
}
