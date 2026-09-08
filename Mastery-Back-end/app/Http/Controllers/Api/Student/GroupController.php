<?php

namespace App\Http\Controllers\Api\Student;

use App\Http\Controllers\Controller;
use App\Http\Resources\GroupResource;
use App\Models\Group;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GroupController extends Controller
{
    use ResolvesStudentProfile;

    public function index(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);

        $groups = $student->groups()
            ->wherePivot('status', 'active')
            ->orderByDesc('groups.start_date')
            ->get();

        return $this->success(
            GroupResource::collection($groups),
            'Groups retrieved successfully'
        );
    }

    public function show(Request $request, Group $group): JsonResponse
    {
        $student = $this->studentFor($request);

        $groupModel = $student->groups()
            ->whereKey($group->getKey())
            ->first();

        if (! $groupModel) {
            return $this->error('Group not found for this student.', 404);
        }

        return $this->success(
            GroupResource::make($groupModel),
            'Group retrieved successfully'
        );
    }
}
