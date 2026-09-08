<?php

namespace App\Actions\Grading;

use App\Actions\Mastery\ProcessGradedAttempt;
use App\Models\Attempt;
use App\Services\Grading\GradingService;
use App\Services\Assessment\AttemptLifecycleService;
use Illuminate\Support\Facades\DB;
use App\Events\AttemptFullyGraded;
use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use App\Models\AssessmentResultRelease;

class GradeAttempt
{
    public function __construct(
        private readonly GradingService $gradingService,
        private readonly AttemptLifecycleService $lifecycle,
    ) {
    }

    public function handle(Attempt $attempt): Attempt
    {
        $graded = DB::transaction(function () use ($attempt) {
            $attempt->load([
                'answers.questionVersion.question',
                'answers.assessmentFormQuestion.question',
            ]);

            $this->gradingService->grade($attempt);
            $this->lifecycle->applyResultSelection($attempt->assessment, $attempt->student_id);

            $attempt->refresh();
            if ($attempt->graded_at && $attempt->assessment->result_release_mode === ResultReleaseModeEnum::IMMEDIATE->value) {
                AssessmentResultRelease::query()->updateOrCreate(
                    ['assessment_id' => $attempt->assessment_id, 'attempt_id' => $attempt->id],
                    [
                        'release_mode' => ResultReleaseModeEnum::IMMEDIATE,
                        'status' => ResultReleaseStatusEnum::RELEASED,
                        'released_at' => now(),
                        'released_by' => null,
                    ]
                );
                $attempt->update(['released_at' => now()]);
            }
            if ($attempt->graded_at
                && $attempt->assessment->result_release_mode === ResultReleaseModeEnum::SCHEDULED->value
                && $attempt->assessment->scheduled_release_at) {
                AssessmentResultRelease::query()->updateOrCreate(
                    ['assessment_id' => $attempt->assessment_id, 'attempt_id' => $attempt->id],
                    [
                        'release_mode' => ResultReleaseModeEnum::SCHEDULED,
                        'status' => ResultReleaseStatusEnum::PENDING,
                        'scheduled_at' => $attempt->assessment->scheduled_release_at,
                    ]
                );
            }

            return $attempt->refresh();
        });
        AttemptFullyGraded::dispatch($graded);
        app(ProcessGradedAttempt::class)->handle($graded);

        return $graded;
    }
}
