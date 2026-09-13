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
            // Notification duplicate-prevention fix: capture whether this
            // attempt's release was ALREADY `released` before this call,
            // via a fresh read taken BEFORE updateOrCreate() below (which
            // unconditionally resets `status` back to PENDING on every call,
            // regardless of prior state — that reset is pre-existing release
            // behavior, untouched here). ReleaseAssessmentResult::handle()
            // is already idempotent for the release record itself; this is
            // purely an additional, read-only before/after check so the
            // student-facing notification — which handle() knows nothing
            // about — is never sent twice for the same already-released
            // result. Grading/release semantics are not altered.
            $wasAlreadyReleased = AssessmentResultRelease::query()
                ->where('assessment_id', $assessment->id)
                ->where('attempt_id', $attempt->id)
                ->where('status', ResultReleaseStatusEnum::RELEASED)
                ->exists();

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
            if ($studentUser && ! $wasAlreadyReleased) {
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
