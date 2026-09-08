<?php

namespace App\Repositories;

use App\Contracts\Repositories\MasteryRepositoryInterface;
use App\Models\MasteryScore;
use Illuminate\Database\Eloquent\Collection;
use App\Models\MasteryEvidence;



class MasteryRepository implements MasteryRepositoryInterface
{
    public function findScore(
        string $studentId,
        string $topicId
    ): ?MasteryScore {
        return MasteryScore::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->first();
    }

    public function getStudentScores(
        string $studentId
    ): Collection {
        return MasteryScore::query()
            ->with('topic')
            ->where('student_id', $studentId)
            ->get();
    }

    public function getEvidenceForScore(
        string $studentId,
        string $topicId
    ): Collection {
        return MasteryEvidence::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->with([
                'attemptAnswer',
                'assessment',
            ])
            ->latest()
            ->get();
    }

    public function upsertScore(
        string $studentId,
        string $topicId,
        array $data
    ): MasteryScore {
        return MasteryScore::query()->updateOrCreate(
            [
                'student_id' => $studentId,
                'topic_id' => $topicId,
            ],
            $data
        );
    }

    public function getEvidence(
        string $studentId,
        string $topicId
    ): Collection {
        return MasteryEvidence::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->orderBy('observed_at')
            ->get();
    }

    public function countEvidence(
        string $studentId,
        string $topicId
    ): int {
        return MasteryEvidence::query()
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->count();
    }

    public function getStudentMastery(
        string $studentId
    ): Collection {
        return MasteryScore::query()
            ->with([
                'topic',
            ])
            ->where('student_id', $studentId)
            ->orderBy('topic_id')
            ->get();
    }

    public function getExplanation(
        string $studentId,
        string $topicId
    ): array {
        $score = MasteryScore::query()
            ->with('topic')
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->first();

        if (! $score) {
            return [
                'score' => null,
                'band' => null,
                'confidence' => null,
                'observation_count' => 0,
                'calculated_at' => null,
                'topic' => null,
                'evidence' => [],
            ];
        }

        $evidence = MasteryEvidence::query()
            ->with([
                'attemptAnswer.attempt.assessment',
            ])
            ->where('student_id', $studentId)
            ->where('topic_id', $topicId)
            ->orderByDesc('observed_at')
            ->get();

        return [
            'score' => $score->score,
            'band' => $score->band,
            'confidence' => $score->confidence,
            'observation_count' => $score->evidence_count ?? $score->observation_count ?? 0,
            'calculated_at' => $score->calculated_at,
            'topic' => $score->topic,
            'evidence' => $evidence,
        ];
    }

    public function getWeaknessMap(
        string $instructorId,
        float $threshold
    ): Collection {
        $user = \App\Models\User::query()->find($instructorId);
        $isAdmin = $user && $user->hasAnyRole([
            \App\Enums\RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            \App\Enums\RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ]);

        $query = MasteryScore::query()
            ->with([
                'student.user',
                'topic',
            ])
            ->where('score', '<', $threshold);

        if (! $isAdmin) {
            $query->whereHas(
                'student.enrolments.instructorScopes',
                fn($q) => $q->where('instructor_id', $instructorId)
            );
        }

        return $query->get()->groupBy('topic_id');
    }
}
