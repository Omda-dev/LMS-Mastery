<?php

namespace Database\Seeders;

use App\Enums\AssessmentStatus;
use App\Enums\AssessmentType;
use App\Enums\RoleEnum;
use App\Models\AcademicNode;
use App\Models\Assessment;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\Diploma;
use App\Models\Group;
use App\Models\LearningCheckpoint;
use App\Models\Playlist;
use App\Models\PlaylistItem;
use App\Models\Student;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;

class GroupLearningPathSeeder extends Seeder
{
    public function run(): void
    {
        // 1. Roles
        Role::firstOrCreate(['name' => RoleEnum::INSTRUCTOR->value, 'guard_name' => 'api']);
        Role::firstOrCreate(['name' => RoleEnum::STUDENT->value, 'guard_name' => 'api']);

        // 2. Users
        $instructor = User::updateOrCreate(
            ['email' => 'instructor@example.com'],
            [
                'name' => 'Instructor User',
                'password' => Hash::make('password'),
            ]
        );
        $instructor->syncRoles([RoleEnum::INSTRUCTOR->value]);

        $studentUserA = User::updateOrCreate(
            ['email' => 'student_a@example.com'],
            [
                'name' => 'Student A',
                'password' => Hash::make('password'),
            ]
        );
        $studentUserA->syncRoles([RoleEnum::STUDENT->value]);

        $studentUserB = User::updateOrCreate(
            ['email' => 'student_b@example.com'],
            [
                'name' => 'Student B',
                'password' => Hash::make('password'),
            ]
        );
        $studentUserB->syncRoles([RoleEnum::STUDENT->value]);

        // Student profiles
        $studentA = Student::updateOrCreate(
            ['user_id' => $studentUserA->id],
            [
                'external_id' => 'STD-GLP-A',
                'full_name' => 'Student A',
                'status' => 'active',
            ]
        );

        $studentB = Student::updateOrCreate(
            ['user_id' => $studentUserB->id],
            [
                'external_id' => 'STD-GLP-B',
                'full_name' => 'Student B',
                'status' => 'active',
            ]
        );

        // 3. Academic Structure
        $academicNode = AcademicNode::query()->firstOrCreate(
            ['title' => 'Web Development Diploma Node'],
            ['level' => 'diploma', 'status' => 'active']
        );

        $diploma = Diploma::query()->firstOrCreate(
            ['crm_external_id' => 'dip-glp-1'],
            ['code' => 'web-dev', 'name' => 'Web Dev Diploma']
        );

        // updateOrCreate for the same reason as the groups below: a course that
        // already exists must still be pointed at its academic node. Without
        // that link getGroupCourse finds nothing, and getCourseSessions then
        // hands every group in the system the same full list of sessions.
        $course = Course::query()->updateOrCreate(
            ['crm_external_id' => 'course-glp-1'],
            [
                'diploma_id' => $diploma->id,
                'academic_node_id' => $academicNode->id,
                'name' => 'Web Development Diploma',
                'is_active' => true,
            ]
        );

        $session1 = CourseSession::query()->firstOrCreate(
            ['crm_external_id' => 'cs-glp-1'],
            [
                'course_id' => $course->id,
                'sequence' => 1,
                'official_start_at' => now(),
                'official_end_at' => now()->addHour(),
            ]
        );

        $session2 = CourseSession::query()->firstOrCreate(
            ['crm_external_id' => 'cs-glp-2'],
            [
                'course_id' => $course->id,
                'sequence' => 2,
                'official_start_at' => now(),
                'official_end_at' => now()->addHour(),
            ]
        );

        $session3 = CourseSession::query()->firstOrCreate(
            ['crm_external_id' => 'cs-glp-3'],
            [
                'course_id' => $course->id,
                'sequence' => 3,
                'official_start_at' => now(),
                'official_end_at' => now()->addHour(),
            ]
        );

        // 4. Groups
        //
        // updateOrCreate, not firstOrCreate: an environment that already has a
        // group by one of these names keeps it, and firstOrCreate would return
        // it untouched — leaving academic_node_id null. A group with no academic
        // node resolves to no diploma, so the session assistant has nothing to
        // retrieve from and answers that the topic is not in the material.
        $group1 = Group::query()->updateOrCreate(
            ['name' => 'Group 1'],
            ['academic_node_id' => $academicNode->id]
        );

        $group2 = Group::query()->updateOrCreate(
            ['name' => 'Group 2'],
            ['academic_node_id' => $academicNode->id]
        );

        // Instructor scope assignments
        $instructor->academicScopeAssignments()->firstOrCreate([
            'diploma_node_id' => $academicNode->id,
            'group_id' => $group1->id,
        ]);
        $instructor->academicScopeAssignments()->firstOrCreate([
            'diploma_node_id' => $academicNode->id,
            'group_id' => $group2->id,
        ]);

        // Enrollments
        if (! $studentA->groups()->where('groups.id', $group1->id)->exists()) {
            $studentA->groups()->attach($group1->id, ['id' => (string) str()->uuid(), 'status' => 'active', 'enrolled_at' => now()]);
        }

        if (! $studentB->groups()->where('groups.id', $group2->id)->exists()) {
            $studentB->groups()->attach($group2->id, ['id' => (string) str()->uuid(), 'status' => 'active', 'enrolled_at' => now()]);
        }

        // 5. Playlist & Playlist Items
        $playlist = Playlist::query()->firstOrCreate(
            ['title' => 'Web Dev Playlist'],
            ['provider' => 'youtube']
        );

        PlaylistItem::query()->firstOrCreate(
            ['playlist_id' => $playlist->id, 'course_session_id' => $session1->id],
            [
                'title' => 'Session 1 Intro Video',
                'video_id' => 'v1111',
                'url' => 'https://youtube.com/watch?v=v1111',
                'duration_seconds' => 600,
                'sequence' => 1,
            ]
        );

        PlaylistItem::query()->firstOrCreate(
            ['playlist_id' => $playlist->id, 'course_session_id' => $session2->id],
            [
                'title' => 'Session 2 Deep Dive Video',
                'video_id' => 'v2222',
                'url' => 'https://youtube.com/watch?v=v2222',
                'duration_seconds' => 1200,
                'sequence' => 2,
            ]
        );

        // 6. Checkpoint & Assessment
        $assessment = Assessment::query()->firstOrCreate(
            ['title' => 'Session 1 Quiz'],
            [
                'type' => AssessmentType::SESSION_QUIZ->value,
                'status' => AssessmentStatus::PUBLISHED->value,
                'created_by' => $instructor->id,
            ]
        );

        $question = \App\Models\Question::query()->firstOrCreate(
            ['source' => 'ai_generated'],
            [
                'difficulty' => 'easy',
                'status' => 'approved',
                'mark' => 5,
            ]
        );

        $version = \App\Models\QuestionVersion::query()->firstOrCreate(
            ['question_id' => $question->id],
            [
                'version' => 1,
                'content' => ['prompt' => 'What is HTML?'],
                'type' => 'mcq',
                'answer_key' => ['A'],
            ]
        );

        $form = \App\Models\AssessmentForm::query()->firstOrCreate(
            ['assessment_id' => $assessment->id, 'form_index' => 1],
            ['version' => '1', 'deterministic_seed' => 'seed-1']
        );

        \App\Models\FormItem::query()->firstOrCreate(
            ['form_id' => $form->id, 'position' => 1],
            ['question_version_id' => $version->id, 'option_order_seed' => 'opt-1']
        );

        LearningCheckpoint::query()->firstOrCreate(
            ['trigger_session_id' => $session1->id],
            [
                'course_id' => $course->id,
                'unlocks_session_id' => $session2->id,
                'assessment_id' => $assessment->id,
                'title' => 'Session 1 Checkpoint Quiz',
                'pass_percentage' => 70.0,
                'is_required' => true,
            ]
        );
    }
}
