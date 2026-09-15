<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\DailyPlanItemStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\ShiftDailyPlanItemRequest;
use App\Http\Requests\Api\Student\SkipDailyPlanItemRequest;
use App\Http\Requests\Api\Student\UpdateStudyAvailabilityRequest;
use App\Http\Resources\DailyPlanItemResource;
use App\Http\Resources\DailyPlanResource;
use App\Http\Resources\StudyAvailabilityResource;
use App\Models\DailyPlanItem;
use App\Services\Planning\DailyPlanGenerationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DailyPlanController extends Controller
{
    use ResolvesStudentProfile;

    /**
     * Get today's daily plan (or target date plan).
     */
    public function index(Request $request, DailyPlanGenerationService $service): JsonResponse
    {
        $student = $this->studentFor($request);
        $date = $request->query('date', now()->toDateString());

        $plan = $service->getOrCreateForDate($student, $date);

        return $this->success(
            DailyPlanResource::make($plan->loadMissing(['items.session'])),
            'Daily plan retrieved successfully'
        );
    }

    /**
     * Force generate / regenerate plan for a target date.
     */
    public function generate(Request $request, DailyPlanGenerationService $service): JsonResponse
    {
        $student = $this->studentFor($request);
        $date = $request->input('date', $request->query('date', now()->toDateString()));

        $plan = $service->generateForDate($student, $date, forceRegenerate: true);

        return $this->success(
            DailyPlanResource::make($plan->loadMissing(['items.session'])),
            'Daily plan generated successfully',
            201
        );
    }

    /**
     * Get student's study availability configuration.
     */
    public function getAvailability(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);

        return $this->success(
            StudyAvailabilityResource::make($student),
            'Study availability retrieved successfully'
        );
    }

    /**
     * Configure student's study availability.
     */
    public function updateAvailability(UpdateStudyAvailabilityRequest $request): JsonResponse
    {
        $student = $this->studentFor($request);

        $minutes = $request->input('available_minutes_per_day', $request->input('available_minutes'));
        $days = $request->input('available_study_days');

        $payload = [];
        if ($minutes !== null) {
            $payload['available_minutes_per_day'] = (int) $minutes;
        }
        if ($days !== null) {
            $payload['available_study_days'] = $days;
        }

        $student->update($payload);

        return $this->success(
            StudyAvailabilityResource::make($student->fresh()),
            'Study availability updated successfully'
        );
    }

    /**
     * Mark a plan item as done (completed).
     */
    public function done(Request $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('done', $item);

        $item->update([
            'status' => DailyPlanItemStatus::COMPLETED->value,
            'completed_at' => now(),
        ]);

        return $this->success(
            DailyPlanItemResource::make($item->fresh()->load('session')),
            'Daily plan item completed successfully'
        );
    }

    /**
     * Skip a plan item with a mandatory reason (forbidden if pinned).
     */
    public function skip(SkipDailyPlanItemRequest $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('skip', $item);

        $item->update([
            'status' => DailyPlanItemStatus::SKIPPED->value,
            'skip_reason' => $request->validated('reason'),
        ]);

        return $this->success(
            DailyPlanItemResource::make($item->fresh()->load('session')),
            'Daily plan item skipped successfully'
        );
    }

    /**
     * Shift a plan item to a new date (retains is_pinned state).
     */
    public function shift(ShiftDailyPlanItemRequest $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('shift', $item);

        $targetDate = $request->input('target_date', $request->input('scheduled_date', $request->input('shifted_to_date')));

        $item->update([
            'status' => DailyPlanItemStatus::SHIFTED->value,
            'shifted_to_date' => $targetDate,
        ]);

        return $this->success(
            DailyPlanItemResource::make($item->fresh()->load('session')),
            'Daily plan item shifted successfully'
        );
    }

    /**
     * Delete a plan item (forbidden if pinned).
     */
    public function destroy(Request $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('delete', $item);

        $item->delete();

        return $this->success([], 'Daily plan item deleted successfully');
    }
}
