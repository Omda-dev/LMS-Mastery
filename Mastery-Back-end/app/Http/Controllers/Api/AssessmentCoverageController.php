<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Assessment;
use App\Services\Assessment\AssessmentCoverageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class AssessmentCoverageController extends Controller
{
    public function show(Assessment $assessment, AssessmentCoverageService $service): JsonResponse
    {
        Gate::authorize('view', $assessment);

        $coverage = $service->compute($assessment);

        return $this->success($coverage, 'Assessment coverage retrieved successfully');
    }
}
