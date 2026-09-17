<?php

namespace App\Services\Assessment;

use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Models\Assessment;
use App\Models\Question;
use Illuminate\Support\Collection;

/**
 * "How many more questions does AI still need to generate for this
 * assessment's SAVED blueprint" — NOT assembly readiness
 * (domain/assessmentCoverage.js / AssessmentAssemblyController::readiness()
 * stays approved-only, unchanged, for delivery purposes).
 *
 * The critical distinction (see the audit): a DRAFT or IN_REVIEW
 * AI-generated question already counts as "generated" here, even though it
 * does NOT yet count toward approved assembly coverage — this is what
 * prevents a background batch from re-requesting a slot a previous batch
 * (or a completely unrelated generation — Question Bank direct generation,
 * or another Assessment's own background task on an overlapping topic) has
 * already produced but a reviewer has not approved yet.
 *
 * Two independent projections (never a fabricated topic x difficulty x type
 * cell — see AssessmentGenerationGap's own docblock for why):
 *   - per (topic, difficulty): any question type
 *   - per question type: any topic/difficulty
 * Both scoped, at the SQL level, to only this blueprint's own topics/types
 * (never a full-bank scan) — this runs before every batch, so it must stay
 * cheap.
 */
class AssessmentGenerationGapService
{
    private const DIFFICULTY_COUNT_KEYS = ['easy' => 'easy_count', 'medium' => 'medium_count', 'hard' => 'hard_count'];

    public function compute(Assessment $assessment): AssessmentGenerationGap
    {
        $assessment->loadMissing('blueprint.rows.topic', 'blueprint.typeCounts');
        $blueprint = $assessment->blueprint;

        if (! $blueprint) {
            return new AssessmentGenerationGap([], []);
        }

        $topicIds = $blueprint->rows->pluck('topic_id')->unique()->values()->all();
        $types = $blueprint->typeCounts
            ->map(fn ($tc) => $tc->question_type instanceof \BackedEnum ? $tc->question_type->value : (string) $tc->question_type)
            ->unique()->values()->all();

        $byTopicDifficulty = $this->countsByTopicDifficulty($topicIds);
        $byType = $this->countsByType($types, $topicIds, $blueprint->rows);

        $topicDifficultyGaps = [];
        foreach ($blueprint->rows as $row) {
            foreach (self::DIFFICULTY_COUNT_KEYS as $difficulty => $countKey) {
                $requested = (int) $row->{$countKey};
                if ($requested <= 0) {
                    continue;
                }
                $counts = $byTopicDifficulty[$row->topic_id.'|'.$difficulty] ?? ['approved' => 0, 'pending_ai' => 0];
                $topicDifficultyGaps[] = [
                    'topic_id' => $row->topic_id,
                    'topic_name' => $row->topic?->name,
                    'difficulty' => $difficulty,
                    'requested' => $requested,
                    'approved' => $counts['approved'],
                    'pending_ai' => $counts['pending_ai'],
                    'missing' => max(0, $requested - $counts['approved'] - $counts['pending_ai']),
                ];
            }
        }

        $typeGaps = [];
        foreach ($blueprint->typeCounts as $typeCount) {
            $requested = (int) $typeCount->item_count;
            if ($requested <= 0) {
                continue;
            }
            $type = $typeCount->question_type instanceof \BackedEnum ? $typeCount->question_type->value : (string) $typeCount->question_type;
            $counts = $byType[$type] ?? ['approved' => 0, 'pending_ai' => 0];
            $typeGaps[] = [
                'question_type' => $type,
                'requested' => $requested,
                'approved' => $counts['approved'],
                'pending_ai' => $counts['pending_ai'],
                'missing' => max(0, $requested - $counts['approved'] - $counts['pending_ai']),
            ];
        }

        return new AssessmentGenerationGap($topicDifficultyGaps, $typeGaps);
    }

    /**
     * @param  list<string>  $topicIds
     * @return array<string, array{approved: int, pending_ai: int}>  keyed by "topic_id|difficulty"
     */
    private function countsByTopicDifficulty(array $topicIds): array
    {
        if ($topicIds === []) {
            return [];
        }

        return $this->coveringQuestions()
            ->whereIn('topic_id', $topicIds)
            ->get(['topic_id', 'difficulty', 'status'])
            ->groupBy(fn (Question $q) => $q->topic_id.'|'.((string) ($q->getRawOriginal('difficulty') ?: 'unknown')))
            ->map(fn (Collection $group) => $this->summarize($group))
            ->all();
    }

    /**
     * @param  list<string>  $types
     * @param  list<string>  $topicIds
     * @param  Collection<int, \App\Models\AssessmentBlueprintRow>|null  $rows
     * @return array<string, array{approved: int, pending_ai: int}>  keyed by question_type
     */
    private function countsByType(array $types, array $topicIds = [], ?Collection $rows = null): array
    {
        if ($types === []) {
            return [];
        }

        $query = $this->coveringQuestions()->whereIn('type', $types);
        if ($topicIds !== []) {
            $query->whereIn('topic_id', $topicIds);
        }

        $questions = $query->get(['type', 'difficulty', 'topic_id', 'status']);

        if (! $rows || $rows->isEmpty()) {
            return $questions
                ->groupBy(fn (Question $q) => (string) ($q->getRawOriginal('type') ?: 'unknown'))
                ->map(fn (Collection $group) => $this->summarize($group))
                ->all();
        }

        $result = [];
        foreach ($types as $type) {
            $approvedSum = 0;
            $pendingAiSum = 0;

            foreach ($rows as $row) {
                foreach (self::DIFFICULTY_COUNT_KEYS as $difficulty => $countKey) {
                    $slotCap = (int) $row->{$countKey};
                    if ($slotCap <= 0) {
                        continue;
                    }

                    $matching = $questions->filter(function (Question $q) use ($type, $row, $difficulty) {
                        $qType = (string) ($q->getRawOriginal('type') ?: 'unknown');
                        $qDiff = $q->difficulty instanceof \BackedEnum ? $q->difficulty->value : (string) $q->difficulty;
                        $qTopic = (string) $q->topic_id;

                        return $qType === $type && $qTopic === (string) $row->topic_id && $qDiff === $difficulty;
                    });

                    $matchingApproved = $matching->filter(fn (Question $q) => $q->status === QuestionStatus::APPROVED)->count();
                    $matchingPending = $matching->filter(fn (Question $q) => in_array($q->status, [QuestionStatus::DRAFT, QuestionStatus::IN_REVIEW], true))->count();

                    $usableApproved = min($matchingApproved, $slotCap);
                    $remainingCap = max(0, $slotCap - $usableApproved);
                    $usablePending = min($matchingPending, $remainingCap);

                    $approvedSum += $usableApproved;
                    $pendingAiSum += $usablePending;
                }
            }

            $result[$type] = [
                'approved' => $approvedSum,
                'pending_ai' => $pendingAiSum,
            ];
        }

        return $result;
    }

    /**
     * Every question that counts toward "covered" for generation-gap
     * purposes: APPROVED (any source — mirrors AssessmentAssemblyController
     * ::readiness()'s own approved query), OR a pending AI-generated
     * question (source ai/ai_generated, status draft/in_review — mirrors
     * that same controller's pendingAiReadiness()). REJECTED, RETIRED and
     * ARCHIVED are never "on their way" to filling a gap, same reasoning as
     * the existing readiness endpoint.
     */
    private function coveringQuestions()
    {
        return Question::query()->where(function ($query) {
            $query->where('status', QuestionStatus::APPROVED->value)
                ->orWhere(function ($pending) {
                    $pending->whereIn('source', [QuestionSource::AI->value, QuestionSource::AI_GENERATED->value])
                        ->whereIn('status', [QuestionStatus::DRAFT->value, QuestionStatus::IN_REVIEW->value]);
                });
        });
    }

    /** @return array{approved: int, pending_ai: int} */
    private function summarize(Collection $questions): array
    {
        return [
            'approved' => $questions->filter(fn (Question $q) => $q->status === QuestionStatus::APPROVED)->count(),
            'pending_ai' => $questions->filter(fn (Question $q) => in_array($q->status, [QuestionStatus::DRAFT, QuestionStatus::IN_REVIEW], true))->count(),
        ];
    }
}
