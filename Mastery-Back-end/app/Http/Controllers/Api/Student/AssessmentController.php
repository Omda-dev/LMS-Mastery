<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\AssessmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\AssessmentResource;
use App\Models\Assessment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssessmentController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $assessments = Assessment::query()
            ->where('status', AssessmentStatus::PUBLISHED->value)
            ->latest()
            ->paginate(20);

        return $this->success([
            'items' => AssessmentResource::collection($assessments)->resolve(),
            'meta' => [
                'current_page' => $assessments->currentPage(),
                'last_page' => $assessments->lastPage(),
                'per_page' => $assessments->perPage(),
                'total' => $assessments->total(),
            ],
        ], 'Assessments retrieved successfully');
    }

    public function show(
        Request $request,
        Assessment $assessment
    ): JsonResponse {
        abort_if(
            $assessment->status !== AssessmentStatus::PUBLISHED,
            404
        );

        $student = $request->user()->student()->firstOrFail();
        $inProgress = $assessment->attempts()
            ->where('student_id', $student->id)
            ->where('state', 'in_progress')
            ->latest('started_at')
            ->first();

        return $this->success([
            ...AssessmentResource::make($assessment)->resolve(),
            'active_attempt_id' => $inProgress?->id,
        ], 'Assessment retrieved successfully');
    }
}
