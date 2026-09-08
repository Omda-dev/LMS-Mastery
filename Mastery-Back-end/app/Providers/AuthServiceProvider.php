<?php

namespace App\Providers;

use App\Enums\RoleEnum;
use App\Models\Assessment;
use App\Models\AttemptAnswer;
use App\Models\Content;
use App\Models\Course;
use App\Models\CourseSession;
use App\Models\GradeProposal;
use App\Models\Group;
use App\Models\LearningMaterial;
use App\Models\MasteryGroup;
use App\Models\Material;
use App\Models\Question;
use App\Models\Student;
use App\Models\Topic;
use App\Models\User;
use App\Policies\AssessmentPolicy;
use App\Policies\AttemptAnswerPolicy;
use App\Policies\ContentPolicy;
use App\Policies\CoursePolicy;
use App\Policies\CourseSessionPolicy;
use App\Policies\GradeProposalPolicy;
use App\Policies\GroupPolicy;
use App\Policies\LearningMaterialPolicy;
use App\Policies\MasteryGroupPolicy;
use App\Policies\MaterialPolicy;
use App\Policies\QuestionPolicy;
use App\Policies\TopicPolicy;
use App\Policies\UserPolicy;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    protected $policies = [
        User::class => UserPolicy::class,
        Course::class => CoursePolicy::class,
        Content::class => ContentPolicy::class,
        CourseSession::class => CourseSessionPolicy::class,
        Material::class => MaterialPolicy::class,
        MasteryGroup::class => MasteryGroupPolicy::class,
        Assessment::class => AssessmentPolicy::class,
        GradeProposal::class => GradeProposalPolicy::class,
        Group::class => GroupPolicy::class,
        AttemptAnswer::class => AttemptAnswerPolicy::class,
        Question::class => QuestionPolicy::class,
        Topic::class => TopicPolicy::class,
        LearningMaterial::class => LearningMaterialPolicy::class,
    ];

    public function boot(): void
    {
        Gate::define(
            'viewOwnMastery',
            function (User $user, mixed $student = null): bool {
                if (! $user->hasRole(RoleEnum::STUDENT->value)) {
                    return false;
                }

                if ($student instanceof Student) {
                    return (string) $user->student?->id === (string) $student->id;
                }

                return $user->student !== null;
            }
        );

        Gate::define(
            'viewWeaknessMap',
            fn ($user): bool => $user->hasAnyRole([
                RoleEnum::INSTRUCTOR->value,
                RoleEnum::ACADEMIC_ADMINISTRATOR->value,
            ])
        );

        Gate::define(
            'releaseAssessmentResult',
            fn (User $user): bool =>
            $user->hasRole(RoleEnum::ACADEMIC_ADMINISTRATOR->value)
        );
    }
}
