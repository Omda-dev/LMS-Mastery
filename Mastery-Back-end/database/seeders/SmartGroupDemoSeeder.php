<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Enrolment;
use App\Models\InstructorScope;
use App\Models\MasteryScore;
use App\Models\Round;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Local-only demo data for testing Smart Groups: 10 instructors (each scoped)
 * and 10 students with a deliberately spread mastery / attempt profile so every
 * rule field matches a predictable, non-trivial subset.
 *
 * Focus topic = the first topic (falls back to a created "Algebra Basics").
 *
 * Expected matches on the focus topic:
 *   topic_mastery  < 60          -> student01..04            (4)
 *   topic_mastery  >= 80         -> student08..10            (3)
 *   mastery_band   = weak        -> student01..03            (3)
 *   mastery_band   = strong      -> student08..10            (3)
 *   attempt_count  >= 3          -> student01..05            (5)
 *   attempt_count  >= 5          -> student01..02            (2)
 *   last_score     >= 70         -> student06..08            (3)
 *   last_activity_at >= now-14d  -> student01..04, student08 (5)
 */
class SmartGroupDemoSeeder extends Seeder
{
    /** @var array<int, array{mastery:int, band:string, attempts:int, lastScore:int|null, lastActivityDaysAgo:int|null}> */
    private const PROFILE = [
        1 => ['mastery' => 25, 'band' => 'weak', 'attempts' => 6, 'lastScore' => 40, 'lastActivityDaysAgo' => 0],
        2 => ['mastery' => 35, 'band' => 'weak', 'attempts' => 5, 'lastScore' => 45, 'lastActivityDaysAgo' => 1],
        3 => ['mastery' => 45, 'band' => 'weak', 'attempts' => 4, 'lastScore' => 55, 'lastActivityDaysAgo' => 6],
        4 => ['mastery' => 55, 'band' => 'developing', 'attempts' => 3, 'lastScore' => 58, 'lastActivityDaysAgo' => 12],
        5 => ['mastery' => 62, 'band' => 'developing', 'attempts' => 3, 'lastScore' => 64, 'lastActivityDaysAgo' => 30],
        6 => ['mastery' => 68, 'band' => 'developing', 'attempts' => 2, 'lastScore' => 72, 'lastActivityDaysAgo' => 45],
        7 => ['mastery' => 74, 'band' => 'developing', 'attempts' => 1, 'lastScore' => 78, 'lastActivityDaysAgo' => 60],
        8 => ['mastery' => 82, 'band' => 'strong', 'attempts' => 1, 'lastScore' => 88, 'lastActivityDaysAgo' => 5],
        9 => ['mastery' => 90, 'band' => 'strong', 'attempts' => 0, 'lastScore' => null, 'lastActivityDaysAgo' => null],
        10 => ['mastery' => 95, 'band' => 'strong', 'attempts' => 0, 'lastScore' => null, 'lastActivityDaysAgo' => null],
    ];

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('SmartGroupDemoSeeder is local/testing only.');

            return;
        }

        DB::transaction(function (): void {
            $topic = Topic::query()->orderBy('created_at')->first()
                ?? Topic::query()->create(['crm_external_id' => 'TOP-SG-DEMO', 'name' => 'Algebra Basics', 'is_active' => true]);

            [$assessment, $form] = $this->baseAssessment();
            $course = Course::query()->first();
            $crmGroup = CrmGroup::query()->first();
            $round = Round::query()->first();

            $this->seedInstructors($course?->id, $crmGroup?->id);
            $this->seedStudents($topic, $assessment, $form, $crmGroup, $round);
        });

        $this->command?->info('Smart Group demo data ready: 10 instructors, 10 students. Focus topic = "'
            .Topic::query()->orderBy('created_at')->value('name').'".');
    }

    private function seedInstructors(?string $courseId, ?string $crmGroupId): void
    {
        foreach (range(1, 10) as $n) {
            $suffix = str_pad((string) $n, 2, '0', STR_PAD_LEFT);

            $user = User::query()->firstOrNew(['email' => "instructor{$suffix}@amit.learning"]);
            $user->name = "Instructor {$suffix}";
            $user->status = 'active';
            if (! $user->exists) {
                $user->password = Hash::make('12345678');
                $user->email_verified_at = now();
            }
            $user->save();
            $user->syncRoles([RoleEnum::INSTRUCTOR->value]);

            InstructorScope::query()->firstOrCreate([
                'instructor_id' => $user->id,
                'course_id' => $courseId,
                'crm_group_id' => $crmGroupId,
            ]);
        }
    }

    private function seedStudents(Topic $topic, Assessment $assessment, AssessmentForm $form, ?CrmGroup $crmGroup, ?Round $round): void
    {
        foreach (self::PROFILE as $n => $profile) {
            $suffix = str_pad((string) $n, 2, '0', STR_PAD_LEFT);

            $user = User::query()->firstOrNew(['email' => "student{$suffix}@amit.learning"]);
            $user->name = "Student {$suffix}";
            $user->status = 'active';
            if (! $user->exists) {
                $user->password = Hash::make('12345678');
                $user->email_verified_at = now();
            }
            $user->save();
            $user->syncRoles([RoleEnum::STUDENT->value]);

            $student = Student::query()->updateOrCreate(
                ['user_id' => $user->id],
                ['external_id' => "STD-DEMO-{$suffix}", 'full_name' => "Student {$suffix}", 'status' => 'active'],
            );

            if ($crmGroup) {
                Enrolment::query()->updateOrCreate(
                    ['student_id' => $student->id, 'crm_group_id' => $crmGroup->id],
                    [
                        'round_id' => $round?->id,
                        'crm_external_id' => "ENR-DEMO-{$suffix}",
                        'status' => 'active',
                        'enrolled_at' => now(),
                    ],
                );
            }

            MasteryScore::query()->updateOrCreate(
                ['student_id' => $student->id, 'topic_id' => $topic->id],
                [
                    'score' => $profile['mastery'],
                    'band' => $profile['band'],
                    'confidence' => 0.8,
                    'evidence_count' => max(1, $profile['attempts']),
                    'calculated_at' => now(),
                ],
            );

            $student->attempts()->delete();
            $this->seedAttempts($student, $assessment, $form, $profile);
        }
    }

    /**
     * @param  array{mastery:int, band:string, attempts:int, lastScore:int|null, lastActivityDaysAgo:int|null}  $profile
     */
    private function seedAttempts(Student $student, Assessment $assessment, AssessmentForm $form, array $profile): void
    {
        if ($profile['attempts'] === 0) {
            return;
        }

        for ($i = 1; $i <= $profile['attempts']; $i++) {
            $isLast = $i === $profile['attempts'];
            $submittedAt = $isLast
                ? now()->subDays($profile['lastActivityDaysAgo'] ?? 0)
                : now()->subDays(($profile['lastActivityDaysAgo'] ?? 0) + ($profile['attempts'] - $i) * 7);

            $score = $isLast
                ? ($profile['lastScore'] ?? 50)
                : max(0, ($profile['lastScore'] ?? 50) - ($profile['attempts'] - $i) * 5);

            $student->attempts()->create([
                'assessment_id' => $assessment->id,
                'form_id' => $form->id,
                'state' => 'submitted',
                'score' => $score,
                'attempt_number' => $i,
                'started_at' => (clone $submittedAt)->subHour(),
                'submitted_at' => $submittedAt,
            ]);
        }
    }

    /**
     * @return array{0: Assessment, 1: AssessmentForm}
     */
    private function baseAssessment(): array
    {
        $assessment = Assessment::query()->first();
        $form = $assessment ? AssessmentForm::query()->where('assessment_id', $assessment->id)->first() : null;

        if ($assessment && $form) {
            return [$assessment, $form];
        }

        $creator = User::query()->whereHas('roles', fn ($q) => $q->where('name', RoleEnum::INSTRUCTOR->value))->value('id')
            ?? User::query()->value('id');

        $assessment ??= Assessment::query()->create([
            'title' => 'Smart Group Demo Quiz',
            'created_by' => $creator,
            'type' => 'graded',
            'is_graded' => true,
            'status' => 'published',
        ]);

        $form ??= AssessmentForm::query()->create([
            'assessment_id' => $assessment->id,
            'form_index' => 1,
            'version' => '1',
            'deterministic_seed' => 'sg-demo-form-1',
        ]);

        return [$assessment, $form];
    }
}
