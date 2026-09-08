<?php

namespace App\Actions\Assessment;

use App\Contracts\Repositories\AssessmentRepositoryInterface;
use App\Models\Assessment;
use Illuminate\Support\Facades\DB;

class UpdateAssessment
{
    public function __construct(
        private readonly AssessmentRepositoryInterface $repository,
    ) {}

    public function handle(
        Assessment $assessment,
        array $data
    ): Assessment {
        return DB::transaction(
            fn() => $this->repository->update(
                $assessment,
                $data
            )
        );
    }
}
