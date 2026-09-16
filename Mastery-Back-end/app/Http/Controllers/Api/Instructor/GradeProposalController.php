<?php

namespace App\Http\Controllers\Api\Instructor;

use App\Actions\Grading\AcceptGradeProposal;
use App\Actions\Grading\AdjustGradeProposal;
use App\Actions\Grading\RejectGradeProposal;
use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Instructor\AcceptGradeProposalRequest;
use App\Http\Requests\Api\Instructor\AdjustGradeProposalRequest;
use App\Http\Requests\Api\Instructor\RejectGradeProposalRequest;
use App\Http\Resources\GradeProposalResource;
use App\Models\GradeProposal;
use App\Support\InstructorScopeGuard;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class GradeProposalController extends Controller
{
    public function __construct(
        private readonly GradeProposalRepositoryInterface $repository,
        private readonly InstructorScopeGuard $scopeGuard,
    ) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        $this->authorize('viewAny', GradeProposal::class);

        $studentIds = $this->scopeGuard->isPrivilegedAdmin($request->user())
            ? null
            : $this->scopeGuard->studentIdsInScope($request->user());

        $proposals = $this->repository->paginatePending(
            (int) $request->input('per_page', 15),
            $studentIds
        );

        return GradeProposalResource::collection($proposals);
    }

    public function show(GradeProposal $proposal): GradeProposalResource
    {
        $this->authorize('view', $proposal);
        $proposal->load(['decisions', 'answer.attempt.student.user', 'answer.attempt.assessment', 'answer.assessmentFormQuestion']);

        return new GradeProposalResource($proposal);
    }

    public function accept(
        AcceptGradeProposalRequest $request,
        GradeProposal $proposal,
        AcceptGradeProposal $action,
    ): GradeProposalResource {
        $this->authorize('accept', $proposal);

        $updated = $action->handle(
            $proposal,
            (string) auth()->id(),
            $request->validated('reason')
        );

        return new GradeProposalResource($updated->load('decisions'));
    }

    public function adjust(
        AdjustGradeProposalRequest $request,
        GradeProposal $proposal,
        AdjustGradeProposal $action,
    ): GradeProposalResource {
        $this->authorize('adjust', $proposal);

        $updated = $action->handle(
            $proposal,
            (float) $request->validated('final_marks'),
            (string) auth()->id(),
            $request->validated('reason')
        );

        return new GradeProposalResource($updated->load('decisions'));
    }

    public function reject(
        RejectGradeProposalRequest $request,
        GradeProposal $proposal,
        RejectGradeProposal $action,
    ): GradeProposalResource {
        $this->authorize('reject', $proposal);

        $manualMarks = $request->validated('manual_marks') !== null
            ? (float) $request->validated('manual_marks')
            : null;

        $updated = $action->handle(
            $proposal,
            (string) auth()->id(),
            $request->validated('reason'),
            $manualMarks
        );

        return new GradeProposalResource($updated->load('decisions'));
    }
}
