<?php

namespace Database\Seeders;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AssessmentForm;
use App\Models\Assignment;
use App\Models\AssignmentTarget;
use App\Models\Attempt;
use App\Models\AttemptAnswer;
use App\Models\Course;
use App\Models\CrmGroup;
use App\Models\Diploma;
use App\Models\Enrolment;
use App\Models\FormItem;
use App\Models\MasteryScore;
use App\Models\PlanItem;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Round;
use App\Models\RevisionPlan;
use App\Models\Student;
use App\Models\Submission;
use App\Models\Topic;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class TestApisSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            $this->command?->warn('TestApisSeeder is intended only for local/testing environments.');

            return;
        }

        DB::transaction(function () {
            Role::firstOrCreate([
                'name' => RoleEnum::STUDENT->value,
                'guard_name' => 'api',
            ]);
            Role::firstOrCreate([
                'name' => RoleEnum::INSTRUCTOR->value,
                'guard_name' => 'api',
            ]);

            $studentUser = User::updateOrCreate(
                ['email' => 'student@amit.learning'],
                [
                    'name' => 'Student',
                    'password' => Hash::make('12345678'),
                    'created_at' => now()->subYear(),
                    'updated_at' => now()->subYear(),
                ]
            );
            $studentUser->syncRoles([RoleEnum::STUDENT->value]);

            $teacherUser = User::updateOrCreate(
                ['email' => 'instructor@amit.learning'],
                [
                    'name' => 'Instructor',
                    'password' => Hash::make('12345678'),
                    'created_at' => now()->subYear(),
                    'updated_at' => now()->subYear(),
                ]
            );
            $teacherUser->syncRoles([RoleEnum::INSTRUCTOR->value]);

            $student = Student::updateOrCreate(
                ['user_id' => $studentUser->id],
                [
                    'external_id' => 'STD-0001',
                    'full_name' => 'Amit Student',
                    'status' => 'active',
                ]
            );

            $diploma = Diploma::updateOrCreate(
                ['crm_external_id' => 'DIP-0001'],
                [
                    'code' => 'DIP-001',
                    'name' => 'Mastery Diploma',
                    'source_system' => 'fixture',
                    'is_active' => true,
                ]
            );

            $course = Course::updateOrCreate(
                ['crm_external_id' => 'COURSE-0001'],
                [
                    'diploma_id' => $diploma->id,
                    'name' => 'Mathematics',
                    'source_system' => 'fixture',
                    'is_active' => true,
                ]
            );

            $round = Round::updateOrCreate(
                ['crm_external_id' => 'ROUND-0001'],
                [
                    'course_id' => $course->id,
                    'name' => '2026 Alpha',
                    'status' => 'active',
                    'is_active' => true,
                ]
            );

            $group = CrmGroup::updateOrCreate(
                ['crm_external_id' => 'GRP-0001'],
                [
                    'course_id' => $course->id,
                    'round_id' => $round->id,
                    'name' => 'Grade 12 - Alpha',
                    'status' => 'active',
                    'is_active' => true,
                ]
            );

            Enrolment::updateOrCreate(
                [
                    'student_id' => $student->id,
                    'crm_group_id' => $group->id,
                ],
                [
                    'round_id' => $round->id,
                    'crm_external_id' => 'ENR-0001',
                    'status' => 'active',
                    'enrolled_at' => now(),
                ]
            );

            $topic = Topic::updateOrCreate(
                ['crm_external_id' => 'TOP-ALGEBRA'],
                [
                    'name' => 'Algebra Basics',
                    'parent_topic_id' => null,
                ]
            );

            $childTopic = Topic::updateOrCreate(
                ['crm_external_id' => 'TOP-LINEAR-EQUATIONS'],
                [
                    'name' => 'Linear Equations',
                    'parent_topic_id' => $topic->id,
                ]
            );

            MasteryScore::updateOrCreate(
                [
                    'student_id' => $student->id,
                    'topic_id' => $topic->id,
                ],
                [
                    'score' => 78,
                    'band' => 'developing',
                ]
            );

            MasteryScore::updateOrCreate(
                [
                    'student_id' => $student->id,
                    'topic_id' => $childTopic->id,
                ],
                [
                    'score' => 55,
                    'band' => 'weak',
                ]
            );

            $plan = RevisionPlan::updateOrCreate(
                ['student_id' => $student->id],
                [
                    'horizon_end' => now()->addWeeks(4)->toDateString(),
                ]
            );

            PlanItem::updateOrCreate(
                [
                    'plan_id' => $plan->id,
                    'topic_id' => $topic->id,
                ],
                [
                    'scheduled_date' => now()->addDays(2)->toDateString(),
                    'status' => 'pending',
                ]
            );

            PlanItem::updateOrCreate(
                [
                    'plan_id' => $plan->id,
                    'topic_id' => $childTopic->id,
                ],
                [
                    'scheduled_date' => now()->addDays(5)->toDateString(),
                    'status' => 'pending',
                ]
            );

            $assignment = Assignment::updateOrCreate(
                [
                    'title' => 'Weekly Homework 1',
                ],
                [
                    'created_by' => $teacherUser->id,
                    'description' => 'Homework for the first week.',
                    'due_at' => now()->addDays(7),
                    'status' => 'published',
                ]
            );

            AssignmentTarget::updateOrCreate(
                [
                    'assignment_id' => $assignment->id,
                    'target_id' => $student->id,
                ],
                [
                    'target_type' => 'student',
                ]
            );

            AssignmentTarget::updateOrCreate(
                [
                    'assignment_id' => $assignment->id,
                    'target_type' => 'group',
                    'target_id' => $group->id,
                ],
                []
            );

            $submission = Submission::updateOrCreate(
                [
                    'assignment_id' => $assignment->id,
                    'student_id' => $student->id,
                ],
                [
                    'status' => 'submitted',
                    'content' => 'Solved all questions and attached notes.',
                    'submitted_at' => now()->subDay(),
                ]
            );

            $assessment = Assessment::updateOrCreate(
                [
                    'title' => 'Chapter 1 Quiz',
                ],
                [
                    'created_by' => $teacherUser->id,
                    'type' => 'graded',
                    'is_graded' => true,
                    'status' => 'published',
                ]
            );

            // type must match the version created below. Form assembly reads it
            // off the question itself, and an approved question with none used to
            // stop a whole assembly run.
            $questionOne = Question::updateOrCreate(
                [
                    'source' => 'human_authored',
                ],
                [
                    'topic_id' => $topic->id,
                    'brief_id' => null,
                    'status' => 'approved',
                    'type' => 'single_choice',
                    'difficulty' => 'easy',
                    'mark' => 1,
                    'language' => 'en',
                ]
            );

            $questionTwo = Question::updateOrCreate(
                [
                    'source' => 'ai_generated',
                ],
                [
                    'topic_id' => $childTopic->id,
                    'brief_id' => null,
                    'status' => 'approved',
                    'type' => 'short_answer',
                    'difficulty' => 'easy',
                    'mark' => 2,
                    'language' => 'en',
                ]
            );

            $versionOne = QuestionVersion::updateOrCreate(
                [
                    'question_id' => $questionOne->id,
                    'version' => 1,
                ],
                [
                    'type' => 'single_choice',
                    'answer_key' => ['4'],
                    'configuration' => ['prompt' => 'What is 2 + 2?', 'options' => ['2', '3', '4', '5']],
                ]
            );

            $versionTwo = QuestionVersion::updateOrCreate(
                [
                    'question_id' => $questionTwo->id,
                    'version' => 1,
                ],
                [
                    'type' => 'short_answer',
                    'answer_key' => ['4'],
                    'configuration' => ['prompt' => 'Solve x + 3 = 7.'],
                ]
            );

            $form = AssessmentForm::updateOrCreate(
                [
                    'assessment_id' => $assessment->id,
                    'form_index' => 1,
                ],
                [
                    'version' => '1',
                    'deterministic_seed' => 'seeded-form-1',
                ]
            );

            $formItemOne = FormItem::updateOrCreate(
                [
                    'form_id' => $form->id,
                    'position' => 1,
                ],
                [
                    'question_version_id' => $versionOne->id,
                    'option_order_seed' => 'seeded-options-1',
                ]
            );

            $formItemTwo = FormItem::updateOrCreate(
                [
                    'form_id' => $form->id,
                    'position' => 2,
                ],
                [
                    'question_version_id' => $versionTwo->id,
                    'option_order_seed' => 'seeded-options-2',
                ]
            );

            $attempt = Attempt::updateOrCreate(
                [
                    'assessment_id' => $assessment->id,
                    'student_id' => $student->id,
                ],
                [
                    'form_id' => $form->id,
                    'state' => 'submitted',
                    'score' => 3,
                    'started_at' => now()->subHours(2),
                    'submitted_at' => now()->subHour(),
                ]
            );

            AttemptAnswer::updateOrCreate(
                [
                    'attempt_id' => $attempt->id,
                    'form_item_id' => $formItemOne->id,
                ],
                [
                    'question_version_id' => $versionOne->id,
                    'answer' => ['4'],
                    'grading_status' => 'auto_graded',
                    'grading_source' => 'automatic',
                    'marks_awarded' => 1,
                ]
            );

            AttemptAnswer::updateOrCreate(
                [
                    'attempt_id' => $attempt->id,
                    'form_item_id' => $formItemTwo->id,
                ],
                [
                    'question_version_id' => $versionTwo->id,
                    'answer' => ['4'],
                    'grading_status' => 'manually_graded',
                    'grading_source' => 'manual',
                    'marks_awarded' => 2,
                ]
            );
        });
    }
}
