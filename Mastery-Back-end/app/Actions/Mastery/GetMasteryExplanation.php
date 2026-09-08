<?php

namespace App\Actions\Mastery;

use App\Contracts\Repositories\MasteryRepositoryInterface;
use App\Services\Mastery\MasteryExplanationService;

class GetMasteryExplanation
{
    public function __construct(
        private readonly MasteryRepositoryInterface $repository,
        private readonly MasteryExplanationService $explanationService,
    ) {}

    public function handle(
        string $studentId,
        string $topicId,
    ): array {
        $explanation = $this->repository->getExplanation(
            $studentId,
            $topicId
        );

        $explanation['summary'] = $this->explanationService->summarize($explanation);

        return $explanation;
    }
}
