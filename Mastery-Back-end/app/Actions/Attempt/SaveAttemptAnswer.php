<?php

namespace App\Actions\Attempt;

use App\Contracts\Repositories\AttemptAnswerRepositoryInterface;
use App\Contracts\Repositories\AttemptRepositoryInterface;
use App\Enums\GradingStatus;
use App\Models\AttemptAnswer;
use App\Models\AssessmentFormQuestion;
use App\Models\FormItem;
use App\Services\Assessment\AttemptLifecycleService;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SaveAttemptAnswer
{
    public function __construct(
        private readonly AttemptRepositoryInterface $attemptRepository,
        private readonly AttemptAnswerRepositoryInterface $answerRepository,
        private readonly AttemptLifecycleService $lifecycle,
    ) {
    }

    public function handle(
        string $attemptId,
        string $studentId,
        string $itemId,
        array $answerData,
    ): AttemptAnswer {
        return DB::transaction(function () use (
            $attemptId,
            $studentId,
            $itemId,
            $answerData
        ) {
            $attempt = $this->attemptRepository->findForStudent(
                $attemptId,
                $studentId
            );

            if (! $attempt) {
                throw new RuntimeException('Attempt not found.');
            }

            $this->lifecycle->expireIfNeeded($attempt);
            $attempt->refresh();

            if (! $attempt->isInProgress()) {
                throw new RuntimeException(
                    'This attempt is no longer editable.'
                );
            }

            $formItem = FormItem::query()
                ->whereKey($itemId)
                ->where('form_id', $attempt->form_id)
                ->first();
            $assembledItem = $formItem ? null : AssessmentFormQuestion::query()
                ->whereKey($itemId)
                ->where('form_id', $attempt->form_id)
                ->first();

            if (! $formItem && ! $assembledItem) {
                throw new RuntimeException(
                    'Question does not belong to this attempt.'
                );
            }

            $rawAnswer = $answerData['answer'] ?? null;
            if (is_string($rawAnswer)) {
                $rawAnswer = [$rawAnswer];
            }
            if (! is_array($rawAnswer)) {
                throw new RuntimeException('Answer must be a string or an array.');
            }

            $payload = [
                'answer' => $rawAnswer,
                'form_item_id' => $formItem?->id,
                'assessment_form_question_id' => $assembledItem?->id,
                'question_version_id' => $formItem?->question_version_id,
                'grading_status' => GradingStatus::PENDING,
            ];

            $answer = $this->answerRepository->findForAttempt(
                $attemptId,
                $itemId
            );

            if ($answer) {
                $updated = $this->answerRepository->update($answer, $payload);
            } else {
                $updated = $this->answerRepository->create([
                    'attempt_id' => $attemptId,
                    ...$payload,
                ]);
            }

            $attempt->update(['last_saved_at' => now()]);

            return $updated;
        });
    }
}
