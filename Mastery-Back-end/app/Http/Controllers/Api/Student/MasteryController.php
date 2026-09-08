<?php

namespace App\Http\Controllers\Api\Student;

use App\Actions\Mastery\GetMasteryExplanation;
use App\Actions\Mastery\GetStudentMasteryMap;
use App\Http\Controllers\Controller;
use App\Http\Resources\MasteryExplanationResource;
use App\Http\Resources\MasteryScoreResource;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MasteryController extends Controller
{
    public function __construct(
        private readonly GetStudentMasteryMap $getStudentMasteryMap,
        private readonly GetMasteryExplanation $getMasteryExplanation,
    ) {}

    public function explanation(string $topicId): MasteryExplanationResource
    {
        $user = auth()->user();
        abort_if($user === null, 401);
        $student = $user->resolveStudentProfile();

        $this->authorize('viewOwnMastery', $student);

        $explanation = $this->getMasteryExplanation->handle(
            $student->id,
            $topicId
        );

        return new MasteryExplanationResource($explanation);
    }

    public function index(): AnonymousResourceCollection
    {
        $user = auth()->user();
        abort_if($user === null, 401);
        $student = $user->resolveStudentProfile();

        $this->authorize('viewOwnMastery', $student);

        $scores = $this->getStudentMasteryMap->handle(
            $student->id
        );

        return MasteryScoreResource::collection($scores);
    }

    public function show(string $topic): MasteryScoreResource
    {
        $user = auth()->user();
        abort_if($user === null, 401);
        $student = $user->resolveStudentProfile();

        $this->authorize('viewOwnMastery', $student);

        $score = $this->getStudentMasteryMap->handle($student->id)
            ->firstWhere('topic_id', $topic);

        abort_if($score === null, 404);

        return new MasteryScoreResource($score);
    }
}
