<?php

namespace App\Actions\Student;

use App\Enums\StudentSessionStatus;
use App\Models\CourseSession;
use App\Models\Group;
use App\Models\Student;
use App\Models\StudentSessionProgress;
use App\Services\LearningPathService;
use Illuminate\Auth\Access\AuthorizationException;

class UpdateStudentSessionProgress
{
    public function __construct(
        private readonly LearningPathService $learningPathService,
    ) {
    }

    public function handle(
        Student $student,
        Group $group,
        CourseSession $session,
        string $status = 'in_progress',
        int $lastWatchedPosition = 0
    ): StudentSessionProgress {
        if (! $this->learningPathService->canAccessSession($student, $group, $session)) {
            throw new AuthorizationException('Session is locked or not authorized for this student.');
        }

        $progressStatus = StudentSessionStatus::from($status);

        $progress = StudentSessionProgress::query()->firstOrCreate(
            [
                'student_id' => $student->id,
                'group_id' => $group->id,
                'course_session_id' => $session->id,
            ],
            [
                'status' => StudentSessionStatus::AVAILABLE,
                'started_at' => now(),
            ]
        );

        $data = [
            'status' => $progressStatus,
            'last_watched_position' => max($lastWatchedPosition, $progress->last_watched_position ?? 0),
            'last_watched_at' => now(),
        ];

        if (! $progress->started_at) {
            $data['started_at'] = now();
        }

        if ($progressStatus === StudentSessionStatus::COMPLETED && ! $progress->completed_at) {
            $data['completed_at'] = now();
        }

        $progress->update($data);

        return $progress->fresh();
    }
}
