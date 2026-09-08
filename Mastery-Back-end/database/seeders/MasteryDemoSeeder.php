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
            'Functions & Scope',
            'Arrays & Objects',
            'Recursion',
            'Time Complexity',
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
                'topic' => 'Variables & Data Types', 'type' => 'true_false', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'The value `NaN` is equal to itself when compared with `===`.',
                'options' => null, 'correct_answer' => ['correct' => false],
                'explanation' => '`NaN === NaN` is false; use `Number.isNaN()` to test for it.',
            ],
            [
                'topic' => 'Variables & Data Types', 'type' => 'multiple_response', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'human', 'marks' => 2,
                'content' => 'Which of the following are primitive types in JavaScript? (select all that apply)',
                'options' => ['string', 'number', 'object', 'symbol', 'array'],
                'correct_answer' => ['correct' => ['string', 'number', 'symbol']],
                'explanation' => 'Objects and arrays are reference types, not primitives.',
            ],
            [
                'topic' => 'Control Flow', 'type' => 'single_choice', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'What does a `break` statement do inside a `for` loop?',
                'options' => ['Skips the current iteration', 'Exits the loop entirely', 'Restarts the loop', 'Throws an error'],
                'correct_answer' => ['correct' => 'Exits the loop entirely'],
                'explanation' => '`continue` skips an iteration; `break` terminates the loop.',
            ],
            [
                'topic' => 'Control Flow', 'type' => 'numeric', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'human', 'marks' => 2,
                'content' => 'How many times does the body of `for (let i = 0; i < 5; i++)` run?',
                'options' => null, 'correct_answer' => ['correct' => '5'],
                'explanation' => 'i takes the values 0,1,2,3,4 — five iterations.',
            ],
            [
                'topic' => 'Control Flow', 'type' => 'short_answer', 'difficulty' => 'hard',
                'status' => 'in_review', 'source' => 'human', 'marks' => 3,
                'content' => 'Explain the difference between `==` and `===` in one sentence.',
                'options' => null, 'correct_answer' => ['model_answer' => '`==` compares after type coercion, `===` compares value and type without coercion.'],
                'explanation' => null,
            ],
            [
                'topic' => 'Functions & Scope', 'type' => 'single_choice', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'human', 'marks' => 2,
                'content' => 'What is the value of a variable accessed before its `let` declaration in the same scope?',
                'options' => ['undefined', 'null', 'ReferenceError (temporal dead zone)', '0'],
                'correct_answer' => ['correct' => 'ReferenceError (temporal dead zone)'],
                'explanation' => '`let` and `const` bindings are hoisted but not initialised.',
            ],
            [
                'topic' => 'Functions & Scope', 'type' => 'code', 'difficulty' => 'hard',
                'status' => 'draft', 'source' => 'human', 'marks' => 4,
                'content' => 'Write a function `once(fn)` that returns a wrapper calling `fn` at most one time and caching its result.',
                'options' => null,
                'correct_answer' => ['starter_code' => "function once(fn) {\n  // your code\n}", 'rubric' => 'Caches result; ignores later calls; preserves `this` and arguments.'],
                'explanation' => null,
            ],
            [
                'topic' => 'Arrays & Objects', 'type' => 'single_choice', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'Which array method creates a new array with the results of calling a function on every element?',
                'options' => ['forEach', 'map', 'filter', 'reduce'],
                'correct_answer' => ['correct' => 'map'],
                'explanation' => '`map` returns a new array of the same length.',
            ],
            [
                'topic' => 'Arrays & Objects', 'type' => 'multiple_response', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'ai', 'marks' => 2,
                'content' => 'Which expressions produce a shallow copy of the array `a`? (select all that apply)',
                'options' => ['[...a]', 'a.slice()', 'Array.from(a)', 'a'],
                'correct_answer' => ['correct' => ['[...a]', 'a.slice()', 'Array.from(a)']],
                'explanation' => 'Assigning `a` copies the reference, not the array.',
            ],
            [
                'topic' => 'Arrays & Objects', 'type' => 'short_answer', 'difficulty' => 'hard',
                'status' => 'rejected', 'source' => 'ai', 'marks' => 3,
                'content' => 'Name the method that merges own enumerable properties from source objects into a target object.',
                'options' => null, 'correct_answer' => ['model_answer' => 'Object.assign'],
                'explanation' => null,
            ],
            [
                'topic' => 'Recursion', 'type' => 'single_choice', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'human', 'marks' => 2,
                'content' => 'What is the essential component that prevents infinite recursion?',
                'options' => ['A base case', 'A global counter', 'A try/catch block', 'A while loop'],
                'correct_answer' => ['correct' => 'A base case'],
                'explanation' => 'The base case stops the recursive descent.',
            ],
            [
                'topic' => 'Recursion', 'type' => 'numeric', 'difficulty' => 'hard',
                'status' => 'in_review', 'source' => 'human', 'marks' => 3,
                'content' => 'For the classic recursive Fibonacci, what is fib(7) given fib(0)=0 and fib(1)=1?',
                'options' => null, 'correct_answer' => ['correct' => '13'],
                'explanation' => '0,1,1,2,3,5,8,13 — index 7 is 13.',
            ],
            [
                'topic' => 'Time Complexity', 'type' => 'single_choice', 'difficulty' => 'easy',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'What is the time complexity of accessing an element in an array by index?',
                'options' => ['O(1)', 'O(log n)', 'O(n)', 'O(n log n)'],
                'correct_answer' => ['correct' => 'O(1)'],
                'explanation' => 'Array index access is constant time.',
            ],
            [
                'topic' => 'Time Complexity', 'type' => 'true_false', 'difficulty' => 'medium',
                'status' => 'approved', 'source' => 'human', 'marks' => 1,
                'content' => 'A binary search on a sorted array of n elements runs in O(log n) time.',
                'options' => null, 'correct_answer' => ['correct' => true],
                'explanation' => 'Each step halves the search space.',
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
                'personalization_enabled' => true,
                'form_count' => 1,
                'randomize_item_order' => true,
                'randomize_option_order' => true,
                'duration_minutes' => 20,
                'attempt_limit' => 3,
                'result_selection_rule' => 'highest',
                'result_release_mode' => 'immediate',
            ],
        );
        $this->syncBlueprint($practice, 12, [
            ['topic' => 'Variables & Data Types', 'weight' => 50, 'easy' => 2, 'medium' => 1, 'hard' => 0],
            ['topic' => 'Control Flow', 'weight' => 50, 'easy' => 1, 'medium' => 1, 'hard' => 0],
        ], $topics, [
            'single_choice' => 3, 'true_false' => 1, 'multiple_response' => 1,
        ]);

        $session = Assessment::updateOrCreate(
            ['title' => 'Programming Fundamentals — Session Quiz'],
            [
                'created_by' => $author->id,
                'type' => 'session_quiz',
                'is_graded' => true,
                'status' => 'draft',
                'personalization_enabled' => false,
                'form_count' => 2,
                'randomize_item_order' => true,
                'randomize_option_order' => true,
                'duration_minutes' => 45,
                'attempt_limit' => 1,
                'result_selection_rule' => 'highest',
                'result_release_mode' => 'manual',
            ],
        );
        $this->syncBlueprint($session, 20, [
            ['topic' => 'Variables & Data Types', 'weight' => 40, 'easy' => 2, 'medium' => 1, 'hard' => 0],
            ['topic' => 'Control Flow', 'weight' => 35, 'easy' => 1, 'medium' => 1, 'hard' => 1],
            ['topic' => 'Functions & Scope', 'weight' => 25, 'easy' => 0, 'medium' => 1, 'hard' => 1],
        ], $topics, [
            'single_choice' => 5, 'multiple_response' => 1, 'true_false' => 1, 'short_answer' => 1,
        ]);

        $final = Assessment::updateOrCreate(
            ['title' => 'Programming Diploma — Final Exam'],
            [
                'created_by' => $author->id,
                'type' => 'diploma_final_exam',
                'is_graded' => true,
                'status' => 'draft',
                'personalization_enabled' => false,
                'form_count' => 3,
                'randomize_item_order' => true,
                'randomize_option_order' => true,
                'duration_minutes' => 120,
                'attempt_limit' => 1,
                'result_selection_rule' => 'first',
                'result_release_mode' => 'scheduled',
            ],
        );
        $this->syncBlueprint($final, 50, [
            ['topic' => 'Recursion', 'weight' => 25, 'easy' => 1, 'medium' => 2, 'hard' => 1],
            ['topic' => 'Time Complexity', 'weight' => 25, 'easy' => 1, 'medium' => 1, 'hard' => 2],
            ['topic' => 'Arrays & Objects', 'weight' => 30, 'easy' => 2, 'medium' => 2, 'hard' => 1],
            ['topic' => 'Functions & Scope', 'weight' => 20, 'easy' => 1, 'medium' => 1, 'hard' => 1],
        ], $topics, [
            'single_choice' => 9, 'multiple_response' => 3, 'true_false' => 2, 'short_answer' => 1, 'code' => 1,
        ]);
    }

    /**
     * @param  list<array{topic: string, weight: int, easy: int, medium: int, hard: int}>  $rows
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
                'weight_percentage' => $row['weight'],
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
