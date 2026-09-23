<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\AssignmentResource;
use App\Models\Assignment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AssignmentController extends Controller
{
    use ResolvesStudentProfile;

    public function index(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);
        $groupIds = $student->groups()->pluck('groups.id');
        $nodeIds = $student->accessibleAcademicNodeIds();

        $assignments = Assignment::query()
            ->where('status', 'published')
            ->where(function ($query) use ($student, $groupIds, $nodeIds) {
                $query
                    ->whereHas('targets', function ($query) use ($student) {
                        $query->where('target_type', 'student')
                            ->where('target_id', $student->id);
                    })
                    ->orWhereHas('targets', function ($query) use ($groupIds) {
                        $query->where('target_type', 'group')
                            ->whereIn('target_id', $groupIds);
                    });

                if ($nodeIds !== []) {
                    $query->orWhereHas('placements', function ($query) use ($nodeIds) {
                        $query->where('status', 'published')
                            ->whereIn('academic_node_id', $nodeIds);
                    });
                }
            })
            ->with([
                'submissions' => function ($query) use ($student) {
                    $query->where('student_id', $student->id);
                },
                'placements.academicNode.parent',
                'attachments',
            ])
            ->latest()
            ->paginate(20);

        return $this->success(
            AssignmentResource::collection($assignments),
            'Assignments retrieved successfully'
        );
    }

    public function show(
        Request $request,
        Assignment $assignment
    ): JsonResponse {
        $student = $this->studentFor($request);

        abort_unless($student->canAccessAssignment($assignment), 403);

        return $this->success(
            AssignmentResource::make($assignment->load([
                'targets',
                'placements.academicNode.parent',
                'submissions' => function ($query) use ($student) {
                    $query->where('student_id', $student->id);
                },
                'attachments',
            ])),
            'Assignment retrieved successfully'
        );
    }
}
