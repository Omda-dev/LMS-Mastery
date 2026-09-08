<?php

namespace App\Contracts\Repositories;

use App\Models\AttemptAnswer;

interface AttemptAnswerRepositoryInterface
{
    public function findForAttempt(
        string $attemptId,
        string $itemId
    ): ?AttemptAnswer;

    public function create(array $data): AttemptAnswer;

    public function update(
        AttemptAnswer $answer,
        array $data
    ): AttemptAnswer;
}
