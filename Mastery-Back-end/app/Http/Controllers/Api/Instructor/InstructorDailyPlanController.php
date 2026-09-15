<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use App\Http\Resources\DailyPlanItemResource;
use App\Models\DailyPlanItem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InstructorDailyPlanController extends Controller
{
    /**
     * Pin a daily plan item (mandatory item).
     */
    public function pin(Request $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('pin', $item);

        $item->update([
            'is_pinned' => true,
            'pinned_by' => $request->user()->id,
            'pinned_at' => now(),
        ]);

        return $this->success(
            DailyPlanItemResource::make($item->fresh()->load('session')),
            'Daily plan item pinned successfully'
        );
    }

    /**
     * Unpin a daily plan item (returns to normal rules).
     */
    public function unpin(Request $request, DailyPlanItem $item): JsonResponse
    {
        $this->authorize('unpin', $item);

        $item->update([
            'is_pinned' => false,
            'pinned_by' => null,
            'pinned_at' => null,
        ]);

        return $this->success(
            DailyPlanItemResource::make($item->fresh()->load('session')),
            'Daily plan item unpinned successfully'
        );
    }
}
