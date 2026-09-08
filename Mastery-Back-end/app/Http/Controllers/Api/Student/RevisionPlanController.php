<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Student\AddRevisionPlanItemRequest;
use App\Http\Resources\RevisionPlanResource;
use App\Models\PlanItem;
use App\Models\RevisionPlan;
use App\Services\Mastery\RevisionPlanGenerator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RevisionPlanController extends Controller
{
    use ResolvesStudentProfile;

    public function index(Request $request, RevisionPlanGenerator $generator): JsonResponse
    {
        $student = $this->studentFor($request);

        $plan = $student->revisionPlans()
            ->with(['items.topic'])
            ->latest()
            ->first();

        if ($plan === null) {
            $plan = $generator->generate($student);
        }

        if ($plan === null) {
            return $this->success(
                [],
                'No revision plan is available yet'
            );
        }

        return $this->success(
            RevisionPlanResource::make($plan->loadMissing('items.topic')),
            'Revision plan retrieved successfully'
        );
    }

    public function show(
        Request $request,
        string $plan
    ): JsonResponse {
        $student = $this->studentFor($request);

        $revisionPlan = $student->revisionPlans()
            ->with('items.topic')
            ->whereKey($plan)
            ->first();

        if (! $revisionPlan) {
            return $this->success(
                [],
                'No revision plan is available yet'
            );
        }

        return $this->success(
            RevisionPlanResource::make($revisionPlan),
            'Revision plan retrieved successfully'
        );
    }

    public function storeItem(AddRevisionPlanItemRequest $request, RevisionPlanGenerator $generator): JsonResponse
    {
        $student = $this->studentFor($request);
        $topicId = $request->validated('topic_id');

        $plan = $student->revisionPlans()->with('items.topic')->latest()->first()
            ?: $generator->generate($student);

        if ($plan === null) {
            $plan = RevisionPlan::query()->create([
                'student_id' => $student->id,
                'horizon_end' => now()->addDays(14)->toDateString(),
            ]);
        }

        $existing = $plan->items()->where('topic_id', $topicId)->first();
        if ($existing) {
            return $this->success(
                RevisionPlanResource::make($plan->loadMissing('items.topic')),
                'Topic is already on your plan'
            );
        }

        PlanItem::query()->create([
            'plan_id' => $plan->id,
            'topic_id' => $topicId,
            'scheduled_date' => now()->toDateString(),
            'status' => 'pending',
        ]);

        return $this->success(
            RevisionPlanResource::make($plan->fresh()->load('items.topic')),
            'Topic added to your plan',
            201
        );
    }
}
