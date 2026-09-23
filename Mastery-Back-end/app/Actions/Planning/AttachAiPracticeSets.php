<?php

namespace App\Actions\Planning;

use App\Actions\Practice\PublishPracticeAssessment;
use App\Enums\QuestionDifficulty;
use App\Enums\QuestionSource;
use App\Enums\QuestionStatus;
use App\Enums\QuestionType;
use App\Models\DailyPlan;
use App\Models\Question;
use App\Models\Topic;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Stores the practice questions an AI generated for a day, and records that
 * they belong to that day's plan.
 *
 * The recording is the point. These questions are written as drafts, and the
 * practice player refuses drafts for good reason: the Question Bank writes the
 * same source and status for a generated question still awaiting its author's
 * acceptance. Being attached to this student's own plan is what separates one
 * from the other, so nothing here is reachable without it.
 *
 * Shared by both directions of the integration: the AI pushing a plan in
 * (AiDailyPlanController) and the backend asking the AI for one
 * (DailyPlanGenerationService). They used to differ — only the first kept the
 * questions — so the same Generate button produced practice or no practice
 * depending on which way the request had travelled.
 */
class AttachAiPracticeSets
{
    /**
     * @param  array<int, mixed>  $practiceSets  the AI's `priority_practice_sets`
     * @return int  how many questions were stored
     */
    public function handle(DailyPlan $plan, array $practiceSets, ?int $createdBy = null): int
    {
        $attachments = [];
        $topicsByPriority = $this->topicsByPriority($plan);
        $fallbackTopicId = $topicsByPriority->first();

        foreach ($practiceSets as $set) {
            if (! is_array($set)) {
                continue;
            }

            $priority = isset($set['priority']) ? (int) $set['priority'] : null;
            $position = 0;

            // The set is generated for a priority tier, and the plan's items
            // carry that same priority — so the tier names the topic. Without
            // it the question is stored with no topic at all, and Practice
            // opened from a plan item filters it straight back out.
            $setTopicId = ($priority !== null ? $topicsByPriority->get($priority) : null) ?? $fallbackTopicId;

            /** @var array<int, Question> $setQuestions */
            $setQuestions = [];

            foreach ($set['questions'] ?? [] as $raw) {
                if (! is_array($raw) || blank($raw['question_text'] ?? null)) {
                    continue;
                }

                $question = $this->store($raw, $createdBy, $setTopicId);
                $setQuestions[] = $question;

                $attachments[$question->id] = [
                    'priority' => $priority,
                    'position' => $position++,
                ];
            }

            // Each tier is sat as its own paper. A day can carry three of them,
            // and a student opening one must never be shown another's
            // questions — so they are three assessments, not three filters over
            // one pool.
            $this->publishSet($plan, $priority, $setTopicId, $setQuestions, $createdBy);
        }

        if ($attachments === []) {
            return 0;
        }

        // sync, not attach: regenerating a day replaces its practice set rather
        // than stacking another copy of it onto the plan.
        $plan->practiceQuestions()->sync($attachments);

        return count($attachments);
    }

    /**
     * Publish one tier's questions as the paper the student sits, and point the
     * tier's plan items at it.
     *
     * The title is what the student reads in their assessments tab, so it names
     * both the tier and the topic — a day with three practice sets otherwise
     * shows three rows there with nothing to tell them apart.
     *
     * @param  array<int, Question>  $questions
     */
    private function publishSet(
        DailyPlan $plan,
        ?int $priority,
        ?string $topicId,
        array $questions,
        ?int $createdBy,
    ): void {
        if ($questions === []) {
            return;
        }

        $student = $plan->student;

        if (! $student) {
            return;
        }

        $topicName = $topicId ? Topic::query()->whereKey($topicId)->value('name') : null;
        $tier = $priority !== null ? "Priority {$priority}" : 'Practice';

        $assessment = app(PublishPracticeAssessment::class)->handle(
            title: 'Daily Plan · '.$tier.($topicName ? " — {$topicName}" : ''),
            questions: $questions,
            student: $student,
            createdBy: $createdBy,
        );

        if (! $assessment) {
            return;
        }

        // A tier's plan items carry the link, so the day's own screen can open
        // the paper. When the AI produced a set for a tier the plan has no item
        // for, the paper is still published and reachable from the assessments
        // tab — it simply has no plan row pointing at it.
        $plan->items()
            ->when($priority !== null, fn ($query) => $query->where('priority', $priority))
            ->when($priority === null, fn ($query) => $query->whereNull('priority'))
            ->update(['practice_assessment_id' => $assessment->id]);
    }

    /**
     * Which topic each priority tier of this plan is about.
     *
     * A tier usually holds a session to study and a practice item drilling it,
     * and the two can name different topics. The practice item's topic is the
     * one that matters: it is what its own button sends when the student opens
     * Practice, so a question filed under the session's topic instead is
     * filtered straight back out.
     *
     * @return \Illuminate\Support\Collection<int, string>
     */
    private function topicsByPriority(DailyPlan $plan): Collection
    {
        return $plan->items()
            ->whereNotNull('topic_id')
            ->get(['priority', 'topic_id', 'activity_type'])
            ->groupBy(fn ($item) => (int) ($item->priority ?? 0))
            ->map(function (Collection $group) {
                $practice = $group->first(fn ($item) => $item->activity_type === 'practice');

                return (string) ($practice ?? $group->first())->topic_id;
            });
    }

    /** @param array<string, mixed> $raw */
    private function store(array $raw, ?int $createdBy, ?string $topicId): Question
    {
        $rawType = strtolower((string) ($raw['question_type'] ?? $raw['type'] ?? 'single_choice'));
        $answer = $raw['correct_answer'] ?? $raw['answer'] ?? null;

        // The AI's own topic_id is honoured when it names a topic that exists;
        // anything else it invents is ignored in favour of the plan's.
        $claimed = $raw['topic_id'] ?? null;
        if ($claimed && Str::isUuid($claimed) && Topic::whereKey($claimed)->exists()) {
            $topicId = (string) $claimed;
        }

        $attributes = [
            'content' => $raw['question_text'],
            'type' => match ($rawType) {
                'mcq', 'single_choice' => QuestionType::SINGLE_CHOICE->value,
                'multiple_response' => QuestionType::MULTIPLE_RESPONSE->value,
                'true_false' => QuestionType::TRUE_FALSE->value,
                'code', 'coding' => QuestionType::CODE->value,
                default => QuestionType::SINGLE_CHOICE->value,
            },
            'difficulty' => match (strtolower((string) ($raw['difficulty'] ?? 'medium'))) {
                'easy' => QuestionDifficulty::EASY->value,
                'hard' => QuestionDifficulty::HARD->value,
                default => QuestionDifficulty::MEDIUM->value,
            },
            'options' => $raw['options'] ?? null,
            'correct_answer' => is_array($answer) ? $answer : ['correct' => $answer],
            'explanation' => $raw['explanation'] ?? null,
            'mark' => isset($raw['mark']) ? (float) $raw['mark'] : 1.0,
            'default_points' => isset($raw['mark']) ? (float) $raw['mark'] : 1.0,
            'source' => QuestionSource::AI->value,
            'status' => QuestionStatus::DRAFT->value,
            'language' => 'en',
            'created_by' => $createdBy,
        ];

        // Only when we resolved one: a question reused by a later plan keeps
        // the topic it already had rather than being blanked.
        if ($topicId !== null) {
            $attributes['topic_id'] = $topicId;
        }

        $aiQuestionId = $raw['ai_question_id'] ?? $raw['id'] ?? (string) Str::uuid();

        return Question::updateOrCreate(
            ['id' => $aiQuestionId],
            $attributes,
        );
    }
}
