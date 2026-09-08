<?php

namespace App\Providers;

use App\Contracts\Repositories\AssessmentRepositoryInterface;
use App\Contracts\Repositories\AttemptAnswerRepositoryInterface;
use App\Contracts\Repositories\AttemptRepositoryInterface;
use App\Contracts\Repositories\CourseSessionRepositoryInterface;
use App\Contracts\Repositories\GradeProposalRepositoryInterface;
use App\Contracts\Repositories\MasteryGroupRepositoryInterface;
use App\Contracts\Repositories\MasteryRepositoryInterface;
use App\Contracts\Repositories\QuestionRepositoryInterface;
use App\Contracts\Repositories\StudentRepositoryInterface;
use App\Repositories\AssessmentRepository;
use App\Repositories\AttemptAnswerRepository;
use App\Repositories\AttemptRepository;
use App\Repositories\CourseSessionRepository;
use App\Repositories\GradeProposalRepository;
use App\Repositories\MasteryGroupRepository;
use App\Repositories\MasteryRepository;
use App\Repositories\QuestionRepository;
use App\Repositories\StudentRepository;
use Illuminate\Support\ServiceProvider;
use App\Contracts\Repositories\Chatbot\AiDocumentRepositoryInterface;
use App\Repositories\Chatbot\AiDocumentRepository;

class RepositoryServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(
            AssessmentRepositoryInterface::class,
            AssessmentRepository::class
        );

        $this->app->bind(
            AttemptRepositoryInterface::class,
            AttemptRepository::class
        );

        $this->app->bind(
            QuestionRepositoryInterface::class,
            QuestionRepository::class
        );

        $this->app->bind(
            MasteryRepositoryInterface::class,
            MasteryRepository::class
        );

        $this->app->bind(
            MasteryGroupRepositoryInterface::class,
            MasteryGroupRepository::class
        );

        $this->app->bind(
            StudentRepositoryInterface::class,
            StudentRepository::class
        );

        $this->app->bind(
            CourseSessionRepositoryInterface::class,
            CourseSessionRepository::class
        );

        $this->app->bind(
            GradeProposalRepositoryInterface::class,
            GradeProposalRepository::class
        );

        $this->app->bind(
            AttemptAnswerRepositoryInterface::class,
            AttemptAnswerRepository::class
        );
        $this->app->bind(
            AiDocumentRepositoryInterface::class,
            AiDocumentRepository::class
        );
    }
}
