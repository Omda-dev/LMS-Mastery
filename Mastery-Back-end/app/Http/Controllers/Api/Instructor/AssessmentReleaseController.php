<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Grading\ReleaseAssessmentResult;
use App\Enums\ResultReleaseModeEnum;
use App\Enums\ResultReleaseStatusEnum;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\ScheduleResultReleaseRequest;
use App\Models\Assessment;
use App\Models\AssessmentResultRelease;
use App\Services\Notifications\InAppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class AssessmentReleaseController extends Controller
{
    public function release(
        Assessment $assessment,
        ReleaseAssessmentResult $action,
    ): JsonResponse {
        Gate::authorize('releaseAssessmentResult');

        $attempts = $assessment->attempts()
            ->whereIn('state', ['submitted', 'auto_submitted', 'graded'])
            ->get();

        if ($attempts->isEmpty()) {
            return response()->json([
                'message' => 'No fully graded attempts are available for release.',
            ], 422);
        }

        $lastReleased = null;
        foreach ($attempts as $attempt) {
            $release = AssessmentResultRelease::query()->updateOrCreate(
                [
                    'assessment_id' => $assessment->id,
                    'attempt_id' => $attempt->id,
                ],
                [
                    'release_mode' => ResultReleaseModeEnum::IMMEDIATE,
                    'status' => ResultReleaseStatusEnum::PENDING,
                ]
            );

            $lastReleased = $action->handle($release, (string) auth()->id());
            $studentUser = $lastReleased->attempt?->student?->user;
            if ($studentUser) {
                app(InAppNotificationService::class)->send($studentUser, 'grade', 'Assessment result released', "Your result for {$assessment->title} is now available.", 'results', ['assessmentId' => $assessment->id]);
            }
        }

        return response()->json([
            'message' => 'Assessment results released successfully.',
            'data' => [
                'id' => $lastReleased->id,
                'assessment_id' => $lastReleased->assessment_id,
                'status' => $lastReleased->status->value ?? $lastReleased->status,
                'released_at' => $lastReleased->released_at,
                'released_by' => $lastReleased->released_by,
            ],
        ]);
    }

    public function schedule(
        ScheduleResultReleaseRequest $request,
        Assessment $assessment,
    ): JsonResponse {
        Gate::authorize('releaseAssessmentResult');

        $attempts = $assessment->attempts()
            ->whereIn('state', ['submitted', 'auto_submitted', 'graded'])
            ->get();
        if ($attempts->isEmpty()) {
            return response()->json(['message' => 'No fully graded attempts are available to schedule.'], 422);
        }
        $scheduled = $attempts->map(fn ($attempt) => AssessmentResultRelease::query()->updateOrCreate(
            ['assessment_id' => $assessment->id, 'attempt_id' => $attempt->id],
            [
                'release_mode' => ResultReleaseModeEnum::SCHEDULED,
                'status' => ResultReleaseStatusEnum::PENDING,
                'scheduled_at' => $request->validated('scheduled_at'),
            ]
        ));

        return response()->json([
            'message' => 'Assessment result release scheduled successfully.',
            'data' => [
                'scheduled_count' => $scheduled->count(),
                'assessment_id' => $assessment->id,
                'status' => ResultReleaseStatusEnum::PENDING->value,
                'release_mode' => ResultReleaseModeEnum::SCHEDULED->value,
                'scheduled_at' => $request->validated('scheduled_at'),
            ],
        ]);
    }
}
