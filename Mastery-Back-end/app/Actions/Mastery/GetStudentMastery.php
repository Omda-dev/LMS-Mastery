<?php

namespace App\Actions\Mastery;

use App\Contracts\Repositories\MasteryRepositoryInterface;
use App\Models\User;

class GetStudentMastery
{
    public function __construct(
        private readonly MasteryRepositoryInterface $repository,
    ) {
    }

    public function handle(User $user)
    {
        return $this->repository->getStudentMastery(
            $user->student->id
        );
    }
}