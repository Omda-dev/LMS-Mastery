<?php

namespace App\Http\Controllers\Api\Student;

use App\Enums\GroupStatus;
use App\Enums\GroupType;
use App\Http\Controllers\Controller;
use App\Models\SmartGroupMembership;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SmartGroupController extends Controller
{
    use ResolvesStudentProfile;

    public function index(Request $request): JsonResponse
    {
        $student = $this->studentFor($request);
        $memberships = SmartGroupMembership::query()
            ->where('student_id', $student->id)
            ->whereHas('group', fn ($query) => $query->where('type', GroupType::SMART->value)->where('status', GroupStatus::ACTIVE->value))
            ->with(['group.focusTopic', 'group.creator'])
            ->latest('matched_at')
            ->get()
            ->map(fn (SmartGroupMembership $membership) => [
                'id' => $membership->id,
                'joined_at' => $membership->matched_at?->toISOString(),
                'source' => $membership->source,
                'group' => [
                    'id' => $membership->group->id,
                    'name' => $membership->group->name,
                    'purpose' => $membership->group->purpose,
                    'source' => $membership->group->source,
                    'topic' => $membership->group->focusTopic?->name,
                    // The id as well as the name: sending a student from their
                    // group into targeted practice needs something the practice
                    // endpoint can filter on, and a topic name is not it.
                    'focus_topic_id' => $membership->group->focus_topic_id,
                ],
            ]);

        return $this->success(['items' => $memberships], 'Your active Smart Groups retrieved successfully');
    }
}
