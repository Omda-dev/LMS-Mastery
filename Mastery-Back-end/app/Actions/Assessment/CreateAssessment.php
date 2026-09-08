<?php

namespace App\Actions\Assessment;

use App\Contracts\Repositories\AssessmentRepositoryInterface;
use App\Models\Assessment;
use Illuminate\Support\Facades\DB;

class CreateAssessment
{
    public function __construct(
        private readonly AssessmentRepositoryInterface $repository,
    ) {}

    public function handle(array $data): Assessment
    {
        return DB::transaction(function () use ($data) {
            return $this->repository->create($data);
        });
    }
}
