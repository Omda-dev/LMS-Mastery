<?php

namespace App\Http\Controllers\Api;

use App\Enums\QuestionDifficulty;
use App\Enums\QuestionReviewAction;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Question\BulkRetireQuestionsRequest;
use App\Http\Requests\Api\Question\StoreQuestionRequest;
use App\Http\Requests\Api\Question\UpdateQuestionRequest;
use App\Http\Resources\QuestionResource;
use App\Models\Question;
use App\Enums\RoleEnum;
use App\Services\Notifications\InAppNotificationService;
use App\Services\Question\QuestionAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class QuestionController extends Controller
{
    /**
     * Phase QB-UX-1/2: server-side pagination, search, and filters (previously
     * a full, unpaginated `get()` with only status/topic_id filtering — QB-UX-0
     * found search/type/difficulty/source were frontend-only, i.e. nonexistent
     * beyond the currently loaded page).
     *
     * Default (no explicit `status`) excludes BOTH archived and retired, so
     * neither clutters the normal working view; an explicit `?status=retired`
     * (or `?status=archived`) still returns exactly those rows — filtering
     * never hides an explicitly requested status.
     */
    public function index(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Question::class);

        $perPage = max(1, min((int) $request->integer('per_page', 20), 100));

        $status = $request->filled('status') ? $request->string('status')->trim()->value() : null;
        abort_if($status !== null && ! in_array($status, QuestionStatus::values(), true), 422, 'Invalid status filter.');

        $type = $request->filled('type') ? $request->string('type')->trim()->value() : null;
        abort_if($type !== null && ! in_array($type, QuestionType::values(), true), 422, 'Invalid type filter.');

        $difficulty = $request->filled('difficulty') ? $request->string('difficulty')->trim()->value() : null;
        abort_if($difficulty !== null && ! in_array($difficulty, QuestionDifficulty::values(), true), 422, 'Invalid difficulty filter.');

        $source = $request->filled('source') ? $request->string('source')->trim()->value() : null;
        abort_if($source !== null && ! in_array($source, QuestionSource::values(), true), 422, 'Invalid source filter.');

        $questions = Question::query()
            ->with(['topic', 'creator', 'reviewer'])
            ->when($status !== null, fn ($query) => $query->where('status', $status))
            ->when($status === null, fn ($query) => $query->whereNotIn('status', [
                QuestionStatus::ARCHIVED->value,
                QuestionStatus::RETIRED->value,
            ]))
            ->when($type !== null, fn ($query) => $query->where('type', $type))
            ->when($difficulty !== null, fn ($query) => $query->where('difficulty', $difficulty))
            ->when($source !== null, fn ($query) => $query->where('source', $source))
            ->when($request->filled('topic_id'), fn ($query) => $query->where('topic_id', $request->string('topic_id')->value()))
            ->when($request->filled('search'), function ($query) use ($request) {
                $term = mb_strtolower($request->string('search')->trim()->value());
                $query->whereRaw('lower(content) like ?', ['%'.$term.'%']);
            })
            ->latest()
            ->paginate($perPage);

        return $this->success([
            'items' => QuestionResource::collection($questions)->resolve(),
            'meta' => [
                'current_page' => $questions->currentPage(),
                'last_page' => $questions->lastPage(),
                'per_page' => $questions->perPage(),
                'total' => $questions->total(),
            ],
            'counts' => $this->statusCounts(),
        ], 'Question bank retrieved successfully');
    }

    public function store(StoreQuestionRequest $request): JsonResponse
    {
        Gate::authorize('create', Question::class);

        $question = DB::transaction(function () use ($request) {
            $validated = $request->validated();
            $answer = $validated['answer'];

            return Question::create([
                'created_by' => $request->user()->id,
                'topic_id' => $validated['topic_id'],
                'type' => $validated['type'],
                'difficulty' => $validated['difficulty'],
                'language' => $validated['language'],
                // Phase QB-UX-1/2, product decision 5: manual creation is
                // always source=human, decided here — never from client
                // input (StoreQuestionRequest now prohibits `source` and
                // `generation_brief` outright). The AI importer is the only
                // writer of source=ai, via a completely separate path.
                'source' => QuestionSource::HUMAN,
                'generation_brief' => null,
                'content' => trim($validated['text']),
                'options' => $answer['options'] ?? null,
                'correct_answer' => collect($answer)->except('options')->all(),
                'explanation' => $validated['explanation'] ?? null,
                'default_points' => $validated['marks'],
                'status' => QuestionStatus::DRAFT,
            ]);
        });

        return $this->success(
            QuestionResource::make($question->load(['topic', 'creator', 'reviewer'])),
            'Question created as Draft',
            201
        );
    }

    public function update(UpdateQuestionRequest $request, Question $question): JsonResponse
    {
        Gate::authorize('update', $question);

        $validated = $request->validated();
        $answer = $validated['answer'];
        $question->update([
            'topic_id' => $validated['topic_id'],
            'type' => $validated['type'],
            'difficulty' => $validated['difficulty'],
            'language' => $validated['language'],
            'content' => trim($validated['text']),
            'options' => $answer['options'] ?? null,
            'correct_answer' => collect($answer)->except('options')->all(),
            'explanation' => $validated['explanation'] ?? null,
            'default_points' => $validated['marks'],
        ]);

        app(InAppNotificationService::class)->sendToRoles(
            [RoleEnum::CONTENT_REVIEWER->value, RoleEnum::ACADEMIC_ADMINISTRATOR->value],
            'approval',
            'Question needs review',
            "{$question->content} was submitted for review.",
            'question-review',
            ['questionId' => $question->id],
            $question->created_by,
        );

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question updated successfully'
        );
    }

    public function destroy(Question $question): JsonResponse
    {
        Gate::authorize('delete', $question);

        $question->update([
            'status' => QuestionStatus::ARCHIVED,
            'reviewed_by' => request()->user()->id,
            'reviewed_at' => now(),
        ]);

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question archived successfully'
        );
    }

    /**
     * Phase QB-UX-1/2: the real, user-facing "delete" action — status =
     * retired, never a hard delete. Distinct from destroy() (archive), which
     * is left unchanged (see the phase report for who/what still legitimately
     * calls it). Any status may be retired except an already-retired one,
     * which is rejected explicitly (409) rather than silently no-opped.
     */
    public function retire(Question $question, QuestionAuditLogger $logger): JsonResponse
    {
        Gate::authorize('retire', $question);

        $question = DB::transaction(function () use ($question, $logger) {
            $locked = Question::query()->lockForUpdate()->findOrFail($question->id);
            abort_if($locked->status === QuestionStatus::RETIRED, 409, 'Question is already retired.');

            $previousStatus = $locked->status;
            $locked->update(['status' => QuestionStatus::RETIRED]);

            $logger->log($locked, request()->user(), QuestionReviewAction::RETIRED, $previousStatus, QuestionStatus::RETIRED);

            return $locked;
        });

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question retired successfully'
        );
    }

    /**
     * Phase QB-UX-1/2: all-or-nothing bulk retire. Every requested id is
     * validated to exist by BulkRetireQuestionsRequest; every row is then
     * re-checked (locked) for "already retired" before any write — one
     * already-retired id fails the whole batch, nothing is mutated.
     */
    public function bulkRetire(BulkRetireQuestionsRequest $request, QuestionAuditLogger $logger): JsonResponse
    {
        Gate::authorize('retireAny', Question::class);

        $ids = $request->validated('question_ids');

        $retired = DB::transaction(function () use ($ids, $logger, $request) {
            $questions = Question::query()->whereIn('id', $ids)->lockForUpdate()->get();
            abort_if($questions->count() !== count($ids), 422, 'One or more questions could not be found.');

            $alreadyRetired = $questions->contains(fn (Question $question) => $question->status === QuestionStatus::RETIRED);
            abort_if($alreadyRetired, 409, 'One or more selected questions are already retired.');

            $actor = $request->user();
            foreach ($questions as $question) {
                $previousStatus = $question->status;
                $question->update(['status' => QuestionStatus::RETIRED]);
                $logger->log($question, $actor, QuestionReviewAction::RETIRED, $previousStatus, QuestionStatus::RETIRED);
            }

            return $questions;
        });

        return $this->success([
            'retired' => $retired->pluck('id')->values()->all(),
            'count' => $retired->count(),
        ], 'Questions retired successfully');
    }

    public function submitForReview(Question $question): JsonResponse
    {
        Gate::authorize('submitForReview', $question);

        $question->update([
            'status' => QuestionStatus::IN_REVIEW,
            'reviewed_by' => null,
            'reviewed_at' => null,
            'rejection_reason' => null,
        ]);

        return $this->success(
            QuestionResource::make($question->fresh()->load(['topic', 'creator', 'reviewer'])),
            'Question submitted for review'
        );
    }

    private function statusCounts(): array
    {
        $counts = Question::query()
            ->selectRaw('status, count(*) as aggregate')
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        return [
            'total' => (int) $counts->sum(),
            'draft' => (int) ($counts[QuestionStatus::DRAFT->value] ?? 0),
            'inReview' => (int) ($counts[QuestionStatus::IN_REVIEW->value] ?? 0),
            'approved' => (int) ($counts[QuestionStatus::APPROVED->value] ?? 0),
            'rejected' => (int) ($counts[QuestionStatus::REJECTED->value] ?? 0),
            'retired' => (int) ($counts[QuestionStatus::RETIRED->value] ?? 0),
        ];
    }
}
