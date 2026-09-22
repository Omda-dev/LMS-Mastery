<?php

namespace App\Http\Controllers\Api\Student;

use App\Actions\AI\EvaluateSessionAiAccess;
use App\Actions\Student\UpdateStudentSessionProgress;
use App\Http\Controllers\Controller;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\PlaylistItem;
use App\Models\Topic;
use App\Services\Chatbot\ChatbotService;
use App\Services\LearningPathService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StudentLearningPathController extends Controller
{
    public function __construct(
        private readonly LearningPathService $learningPathService,
        private readonly ChatbotService $chatbotService,
    ) {
    }

    public function learningPath(Request $request, Group $group): JsonResponse
    {
        $student = $request->user()->resolveStudentProfile();
        if (! $this->learningPathService->isStudentInGroup($student, $group)) {
            return $this->error('Forbidden. You do not belong to this group.', 403);
        }

        $path = $this->learningPathService->getStudentLearningPath($student, $group);

        return $this->success($path, 'Student learning path retrieved successfully');
    }

    public function currentPosition(Request $request, Group $group): JsonResponse
    {
        $student = $request->user()->resolveStudentProfile();
        if (! $this->learningPathService->isStudentInGroup($student, $group)) {
            return $this->error('Forbidden. You do not belong to this group.', 403);
        }

        $position = $this->learningPathService->getStudentCurrentPosition($student, $group);

        return $this->success($position, 'Student current position retrieved successfully');
    }

    public function showSession(Request $request, Group $group, CourseSession $session): JsonResponse
    {
        $student = $request->user()->resolveStudentProfile();
        if (! $this->learningPathService->canAccessSession($student, $group, $session)) {
            return $this->error('Forbidden. This session is locked or unreleased for your group.', 403);
        }

        $playlistItem = PlaylistItem::query()->where('course_session_id', $session->id)->first();

        return $this->success([
            'id' => $session->id,
            'sequence' => $session->sequence,
            'official_start_at' => $session->official_start_at,
            'official_end_at' => $session->official_end_at,
            'video' => $playlistItem ? [
                'id' => $playlistItem->id,
                'provider' => $playlistItem->provider,
                'video_id' => $playlistItem->video_id,
                'url' => $playlistItem->url,
                'title' => $playlistItem->title,
                'duration_seconds' => $playlistItem->duration_seconds,
            ] : null,
            'materials' => $this->sessionMaterials($group, $session),
            'topics' => $this->sessionTopics($session),
        ], 'Session details retrieved successfully');
    }

    public function video(Request $request, Group $group, CourseSession $session): JsonResponse
    {
        $student = $request->user()->resolveStudentProfile();
        if (! $this->learningPathService->canAccessSession($student, $group, $session)) {
            return $this->error('Forbidden. Access denied to locked session video.', 403);
        }

        $playlistItem = PlaylistItem::query()->where('course_session_id', $session->id)->first();
        if (! $playlistItem) {
            return $this->error('No video available for this session.', 404);
        }

        return $this->success([
            'id' => $playlistItem->id,
            'provider' => $playlistItem->provider,
            'video_id' => $playlistItem->video_id,
            'url' => $playlistItem->url,
            'title' => $playlistItem->title,
            'duration_seconds' => $playlistItem->duration_seconds,
        ], 'Session video retrieved successfully');
    }

    public function updateProgress(
        Request $request,
        Group $group,
        CourseSession $session,
        UpdateStudentSessionProgress $action
    ): JsonResponse {
        $student = $request->user()->resolveStudentProfile();
        $validated = $request->validate([
            'status' => 'nullable|string|in:available,in_progress,completed',
            'last_watched_position' => 'nullable|integer|min:0',
        ]);

        $progress = $action->handle(
            $student,
            $group,
            $session,
            $validated['status'] ?? 'in_progress',
            (int) ($validated['last_watched_position'] ?? 0)
        );

        return $this->success([
            'status' => $progress->status->value,
            'last_watched_position' => $progress->last_watched_position,
            'completed_at' => $progress->completed_at?->toISOString(),
        ], 'Session progress updated successfully');
    }

    public function completeSession(
        Request $request,
        Group $group,
        CourseSession $session,
        UpdateStudentSessionProgress $action
    ): JsonResponse {
        $student = $request->user()->resolveStudentProfile();
        $progress = $action->handle(
            $student,
            $group,
            $session,
            'completed'
        );

        return $this->success([
            'status' => $progress->status->value,
            'completed_at' => $progress->completed_at?->toISOString(),
        ], 'Session marked as completed');
    }

    public function askAi(
        Request $request,
        Group $group,
        CourseSession $session,
        EvaluateSessionAiAccess $aiAccessAction
    ): JsonResponse {
        $student = $request->user()->resolveStudentProfile();
        $aiAccessAction->handle($student, $group, $session);

        $request->validate([
            'message' => 'required|string|max:1000',
            'thread_id' => 'nullable|string',
        ]);

        $message = $request->input('message');
        $threadId = $request->input('thread_id') ?? (string) str()->uuid();

        $thread = $this->chatbotService->threadFor($request->user(), $threadId);
        if (! $thread) {
            $thread = $this->chatbotService->createThread($request->user(), [
                'session_id' => $threadId,
                'diploma_id' => $this->diplomaSlugFor($student, $group),
                'module_id' => (int) ceil($session->sequence / 5),
                'group_id' => $group->id,
                'session_name' => 'Session '.$session->sequence.' Assistant',
            ]);
        }

        $result = $this->chatbotService->ask($request->user(), $threadId, $message);

        return $this->success([
            'learning_context' => [
                'group_id' => $group->id,
                'course_session_id' => $session->id,
                'sequence' => $session->sequence,
            ],
            'answer' => $result['answer'] ?? $result['reply'] ?? '',
            'citations' => $result['citations'] ?? [],
            'refused' => $result['refused'] ?? false,
        ], 'Session AI response generated successfully');
    }

    /**
     * The AI service stores documents under a diploma slug — "full_stack",
     * "ai" — so a raw academic_node_id UUID matches nothing and retrieval comes
     * back empty, which reads to the student as "I have not read this session".
     *
     * Derived the same way ChatController does it: the diploma title, slugged
     * with underscores. The route's own group is preferred so the answer stays
     * tied to the session being viewed, with the student's chat placement as a
     * fallback for a group that carries no academic node.
     */
    private function diplomaSlugFor($student, Group $group): string
    {
        $title = $group->academicNode?->title;

        if (blank($title)) {
            $title = $student?->chatPlacement()['diploma_name'] ?? null;
        }

        $slug = Str::slug((string) $title, '_');

        return $slug !== '' ? $slug : 'default_diploma';
    }

    /**
     * The files a student may open alongside this session's video.
     *
     * The two conditions mirror LearningMaterialController::download exactly —
     * the approved statuses, and a material that is either diploma-wide or this
     * group's. Listing anything looser would hand the student a link that the
     * download endpoint then refuses with 403.
     *
     * Materials are filed against the academic session node, so a session with
     * no academic_node_id recorded has none rather than borrowing another
     * session's.
     *
     * @return array<int, array<string, mixed>>
     */
    private function sessionMaterials(Group $group, CourseSession $session): array
    {
        if (! $session->academic_node_id) {
            return [];
        }

        return LearningMaterial::query()
            ->where('session_node_id', $session->academic_node_id)
            ->whereIn('status', ['indexed', 'published'])
            ->where(fn ($query) => $query
                ->whereNull('group_id')
                ->orWhere('group_id', $group->id))
            ->orderBy('name')
            ->get()
            ->map(fn (LearningMaterial $material) => [
                'id' => $material->id,
                'name' => $material->name,
                'mime_type' => $material->mime_type,
                'size_bytes' => $material->size_bytes,
            ])
            ->values()
            ->all();
    }

    /**
     * @return array<int, array{id: string, name: string}>
     */
    private function sessionTopics(CourseSession $session): array
    {
        if (! $session->academic_node_id) {
            return [];
        }

        return Topic::query()
            ->leafTopics()
            ->active()
            ->where('session_node_id', $session->academic_node_id)
            ->ordered()
            ->get(['id', 'name'])
            ->map(fn (Topic $topic) => [
                'id' => $topic->id,
                'name' => $topic->name,
            ])
            ->values()
            ->all();
    }
}
