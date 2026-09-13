<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Assessment\SaveBlueprintRequest;
use App\Http\Resources\BlueprintResource;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Services\Assessment\BlueprintMarkAllocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AssessmentBlueprintController extends Controller
{
    public function __construct(private readonly BlueprintMarkAllocationService $markAllocation)
    {
    }

    public function show(Assessment $assessment): JsonResponse
    {
        Gate::authorize('viewAny', Assessment::class);
        $blueprint = $assessment->blueprint()->with(['assessment', 'rows.topic', 'typeCounts'])->first();

        return $this->success($blueprint ? BlueprintResource::make($blueprint) : [
            'assessment_id' => $assessment->id,
            'assessment_title' => $assessment->title,
            'assessment_type' => $assessment->type->value,
            'total_marks' => 0,
            'complete' => false,
            'incomplete_reasons' => ['missing_blueprint'],
            'rows' => [],
            'type_counts' => [],
        ], 'Blueprint retrieved successfully');
    }

    public function update(SaveBlueprintRequest $request, Assessment $assessment): JsonResponse
    {
        Gate::authorize('update', $assessment);
        $validated = $request->validated();

        $blueprint = DB::transaction(function () use ($assessment, $validated) {
            $blueprint = AssessmentBlueprint::updateOrCreate(
                ['assessment_id' => $assessment->id],
                ['total_marks' => $validated['total_marks']]
            );
            $blueprint->rows()->delete();
            $blueprint->typeCounts()->delete();
            foreach ($validated['rows'] as $row) {
                $blueprint->rows()->create($row);
            }
            foreach ($validated['type_counts'] as $typeCount) {
                $blueprint->typeCounts()->create($typeCount);
            }

            // Marks-architecture fix: (re)compute the AI's mark allocation
            // for THIS blueprint every time it is saved, using only this
            // blueprint's own total_marks + aggregate difficulty counts
            // (never topic weighting, never a Laravel-side reimplementation
            // of allocate_integer_marks()). Best-effort — a save never fails
            // because the allocator is unreachable; see the service's
            // own docblock.
            $this->markAllocation->allocate($blueprint);

            return $blueprint;
        });

        return $this->success(
            BlueprintResource::make($blueprint->load(['assessment.blueprint.rows', 'assessment.blueprint.typeCounts', 'rows.topic', 'typeCounts'])),
            'Blueprint saved successfully'
        );
    }
}
