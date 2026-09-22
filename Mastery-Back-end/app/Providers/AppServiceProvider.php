<?php

namespace App\Providers;

use App\Contracts\AI\AiGradingClientInterface;
use App\Contracts\Chatbot\ChatbotClientInterface;
use App\Contracts\Chatbot\EmbeddingClientInterface;
use App\Contracts\CodeExecution\CodeExecutionProviderInterface;
use App\Models\AcademicNode;
use App\Models\User;
use App\Observers\AcademicNodeObserver;
use App\Observers\UserObserver;
use App\Services\AI\HttpAiGradingClient;
use App\Services\AI\NullAiGradingClient;
use App\Services\Chatbot\LocalChatbotClient;
use App\Services\Chatbot\LocalEmbeddingClient;
use App\Services\Chatbot\NullChatbotClient;
use App\Services\CodeExecution\Providers\Judge0CodeExecutionProvider;
use App\Services\CodeExecution\Providers\NullCodeExecutionProvider;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // AI-assisted grading integration: only 'http' + ai_grading.enabled=true
        // ever binds a client capable of calling the externally-owned AI
        // grading service (see AI/, not touched by this integration). Every
        // other combination binds the null client, so an AI-eligible
        // REVIEW_REQUIRED answer always safely stays in the Grading Queue —
        // same fail-closed pattern as the CodeExecutionProviderInterface
        // binding just below.
        $this->app->bind(
            AiGradingClientInterface::class,
            config('ai_grading.enabled') && config('ai_grading.client') === 'http'
                ? HttpAiGradingClient::class
                : NullAiGradingClient::class
        );

        $this->app->bind(
            ChatbotClientInterface::class,
            config('chatbot.enabled', false) ? LocalChatbotClient::class : NullChatbotClient::class
        );

        $this->app->bind(
            EmbeddingClientInterface::class,
            LocalEmbeddingClient::class
        );

        // Code V2: only 'judge0' + code_execution.enabled=true ever binds a
        // provider capable of talking to a real (externally deployed, never
        // installed by this codebase) execution service. Every other
        // combination — including this development environment's default,
        // where no such service exists — binds the null provider, so a code
        // submission always fails closed to manual review rather than ever
        // attempting local execution.
        $this->app->bind(
            CodeExecutionProviderInterface::class,
            config('code_execution.enabled') && config('code_execution.provider') === 'judge0'
                ? Judge0CodeExecutionProvider::class
                : NullCodeExecutionProvider::class
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return config('app.frontend_url')."/password-reset/$token?email={$notifiable->getEmailForPasswordReset()}";
        });

        User::observe(UserObserver::class);
        AcademicNode::observe(AcademicNodeObserver::class);

        // Code V2 audit finding: these three explicit registrations were
        // exact duplicates of Laravel's own automatic event discovery
        // (confirmed via `php artisan event:list` showing each listener
        // registered twice — once by name here, once as `Listener@handle`).
        // A 4th pair, MasteryScoreChanged -> RecordMasteryScoreSnapshot,
        // ALWAYS relied on discovery alone (it was never listed here at
        // all), proving discovery is this app's real registration mechanism
        // and these three lines were the redundant ones, not the other way
        // around — so they are removed rather than disabling discovery.
        // Every pre-existing auto-grader (single/multiple choice, true/false,
        // numeric, short answer) is a pure function of the stored answer, so
        // grading twice was silently harmless before; Code V2's execution
        // grading calls an external service per test case, so the same
        // double-dispatch would have silently doubled every code
        // submission's sandbox calls. See CodeQuestionGradingTest's
        // test_a_submission_calls_the_execution_provider_exactly_once_per_test_case_never_twice
        // for the regression guard.
    }
}
