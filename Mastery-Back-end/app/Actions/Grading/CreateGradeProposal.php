<?php

namespace App\Actions\Grading;

use App\Contracts\AI\AiGradingClientInterface;
use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Models\AttemptAnswer;
use App\Models\GradeProposal;
use Illuminate\Support\Facades\DB;

class CreateGradeProposal
{
    public function __construct(
        private readonly AiGradingClientInterface $aiClient,
        private readonly GradeProposalRepositoryInterface $repository,
    ) {}

    public function handle(
        AttemptAnswer $answer
    ): ?GradeProposal {
        $result = $this->aiClient->proposeGrade($answer);

        if ($result === null) {
            return null;
        }

        $confidence = (float) $result['confidence'];

        $threshold = config(
            'mastery.ai_grading_confidence_threshold',
            0.80
        );

        if ($confidence < $threshold) {
            return null;
        }

        return DB::transaction(
            fn() => $this->repository->create([
                'attempt_answer_id' => $answer->id,
                'proposed_marks' => $result['proposed_marks'],
                'confidence' => $confidence,
                'justification' => $result['justification'],
                'model_version' => $result['model_version'],
                'status' => \App\Enums\GradeProposalStatus::PENDING,
            ])
        );
    }
}
