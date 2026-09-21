<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentBlueprint;
use App\Models\Question;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Additive demo content so the Question Bank and Assessment Builder pages open
 * with real, editable rows. Safe to re-run: every record is matched by a stable
 * natural key and updated in place, never duplicated. Nothing is deleted.
 */
class MasteryDemoSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('MasteryDemoSeeder is intended only for local/testing environments.');

            return;
        }

        $author = $this->author();

        DB::transaction(function () use ($author) {
            $topics = $this->seedTopics();
            $this->seedQuestions($author, $topics);
            $this->seedAssessments($author, $topics);
        });

        $this->command?->info('Demo content ready: '.Topic::query()->where('kind', 'topic')->count().' topics, '
            .Question::query()->count().' questions, '.Assessment::query()->count().' assessments.');
    }

    private function author(): User
    {
        return User::query()->whereHas('roles', fn ($query) => $query->whereIn('name', [
            RoleEnum::INSTRUCTOR->value,
            RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            RoleEnum::SYSTEM_ADMINISTRATOR->value,
        ]))->orderBy('id')->firstOrFail();
    }

    /**
     * @return array<string, Topic>
     */
    private function seedTopics(): array
    {
        $group = Topic::updateOrCreate(
            ['name' => 'Programming Fundamentals', 'kind' => Topic::KIND_GROUP],
            ['status' => Topic::STATUS_ACTIVE, 'display_order' => 0, 'parent_topic_id' => null],
        );

        $leaves = [
            'Variables & Data Types',
            'Control Flow',
        ];

        $topics = [];
        foreach ($leaves as $index => $name) {
            $topics[$name] = Topic::updateOrCreate(
                ['name' => $name, 'kind' => Topic::KIND_TOPIC],
                [
                    'parent_topic_id' => $group->id,
                    'status' => Topic::STATUS_ACTIVE,
                    'display_order' => $index + 1,
                ],
            );
        }

        return $topics;
    }

    /**
     * @param  array<string, Topic>  $topics
     */
    private function seedQuestions(User $author, array $topics): void
    {
        $bank = [
            [
                'topic' => 'Variables & Data Types', 'type' => 'single_choice', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'In JavaScript, which keyword declares a variable that cannot be reassigned?',
                'options' => ['var', 'let', 'const', 'static'], 'correct_answer' => ['correct' => 'const'],
                'explanation' => '`const` creates a block-scoped binding that cannot be reassigned.',
            ],
            [
                'topic' => 'Control Flow', 'type' => 'true_false', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'The value `NaN` is equal to itself when compared with `===`.',
                'options' => null, 'correct_answer' => ['correct' => false],
                'explanation' => '`NaN === NaN` is false; use `Number.isNaN()` to test for it.',
            ],
        ];

        foreach ($bank as $row) {
            $topic = $topics[$row['topic']] ?? null;
            if (! $topic) {
                continue;
            }

            Question::updateOrCreate(
                ['content' => $row['content']],
                [
                    'created_by' => $author->id,
                    'topic_id' => $topic->id,
                    'type' => $row['type'],
                    'difficulty' => $row['difficulty'],
                    'language' => 'en',
                    'source' => $row['source'],
                    'options' => $row['options'],
                    'correct_answer' => $row['correct_answer'],
                    'explanation' => $row['explanation'],
                    'default_points' => $row['marks'],
                    'status' => $row['status'],
                ],
            );
        }
    }

    /**
     * @param  array<string, Topic>  $topics
     */
    private function seedAssessments(User $author, array $topics): void
    {
        $practice = Assessment::updateOrCreate(
            ['title' => 'JavaScript Basics — Practice Quiz'],
            [
                'created_by' => $author->id,
                'type' => 'practice_quiz',
                'is_graded' => false,
                'status' => 'draft',
                'form_count' => 1,
                'randomize_item_order' => true,
                'randomize_option_order' => true,
                'duration_minutes' => 20,
                'attempt_limit' => 3,
                'result_selection_rule' => 'highest',
                'result_release_mode' => 'immediate',
            ],
        );
        $this->syncBlueprint($practice, 2, [
            ['topic' => 'Variables & Data Types', 'easy' => 1, 'medium' => 0, 'hard' => 0],
            ['topic' => 'Control Flow', 'easy' => 1, 'medium' => 0, 'hard' => 0],
        ], $topics, [
            'single_choice' => 1, 'true_false' => 1,
        ]);
    }

    /**
     * @param  list<array{topic: string, easy: int, medium: int, hard: int}>  $rows
     * @param  array<string, Topic>  $topics
     * @param  array<string, int>  $typeCounts
     */
    private function syncBlueprint(Assessment $assessment, float $totalMarks, array $rows, array $topics, array $typeCounts): void
    {
        $blueprint = AssessmentBlueprint::updateOrCreate(
            ['assessment_id' => $assessment->id],
            ['total_marks' => $totalMarks],
        );

        $blueprint->rows()->delete();
        $blueprint->typeCounts()->delete();

        foreach ($rows as $row) {
            $topic = $topics[$row['topic']] ?? null;
            if (! $topic) {
                continue;
            }
            $blueprint->rows()->create([
                'topic_id' => $topic->id,
                'easy_count' => $row['easy'],
                'medium_count' => $row['medium'],
                'hard_count' => $row['hard'],
            ]);
        }

        foreach ($typeCounts as $type => $count) {
            $blueprint->typeCounts()->create([
                'question_type' => $type,
                'item_count' => $count,
            ]);
        }
    }
}
