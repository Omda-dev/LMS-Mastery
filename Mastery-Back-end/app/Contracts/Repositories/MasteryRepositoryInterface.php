<?php

namespace App\Contracts\Repositories;

use App\Models\MasteryScore;
use Illuminate\Database\Eloquent\Collection;


interface MasteryRepositoryInterface
{
    public function findScore(
        string $studentId,
        string $topicId
    ): ?MasteryScore;

    public function getStudentScores(
        string $studentId
    ): Collection;

    public function getEvidenceForScore(
        string $studentId,
        string $topicId
    ): Collection;

    public function upsertScore(
        string $studentId,
        string $topicId,
        array $data
    ): MasteryScore;

    public function getEvidence(
        string $studentId,
        string $topicId
    ): Collection;

    public function countEvidence(
        string $studentId,
        string $topicId
    ): int;

    public function getStudentMastery(
        string $studentId
    ): Collection;

    public function getExplanation(
        string $studentId,
        string $topicId
    ): array;

    public function getWeaknessMap(
        string $instructorId,
        float $threshold
    ): Collection;
}
