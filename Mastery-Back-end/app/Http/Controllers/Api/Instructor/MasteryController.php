<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Actions\Mastery\GetWeaknessMap;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

class MasteryController extends Controller
{
    public function __construct(
        private readonly GetWeaknessMap $getWeaknessMap,
    ) {}

    public function weaknessMap(
        Request $request
    ): JsonResponse {
        Gate::authorize('viewWeaknessMap');

        $threshold = (float) $request->input(
            'threshold',
            60
        );

        $result = $this->getWeaknessMap->handle(
            auth()->id(),
            $threshold
        );

        return response()->json([
            'data' => $result,
        ]);
    }
}
