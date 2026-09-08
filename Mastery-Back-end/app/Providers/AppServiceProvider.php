<?php

namespace App\Providers;

use App\Contracts\AI\AiGradingClientInterface;
use App\Contracts\Chatbot\ChatbotClientInterface;
use App\Contracts\Chatbot\EmbeddingClientInterface;
use App\Events\AttemptFullyGraded;
use App\Events\AttemptSubmitted;
use App\Events\MasteryEvidenceChanged;
use App\Listeners\GradeSubmittedAttempt;
use App\Listeners\ProcessMasteryAfterAttemptGraded;
use App\Listeners\RecalculateStudentMastery;
use App\Models\User;
use App\Observers\UserObserver;
use App\Services\AI\NullAiGradingClient;
use App\Services\Chatbot\LocalChatbotClient;
use App\Services\Chatbot\LocalEmbeddingClient;
use App\Services\Chatbot\NullChatbotClient;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            AiGradingClientInterface::class,
            NullAiGradingClient::class
        );

        $this->app->bind(
            ChatbotClientInterface::class,
            config('chatbot.enabled', false) ? LocalChatbotClient::class : NullChatbotClient::class
        );

        $this->app->bind(
            EmbeddingClientInterface::class,
            LocalEmbeddingClient::class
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

        Event::listen(AttemptSubmitted::class, GradeSubmittedAttempt::class);
        Event::listen(AttemptFullyGraded::class, ProcessMasteryAfterAttemptGraded::class);
        Event::listen(MasteryEvidenceChanged::class, RecalculateStudentMastery::class);
    }
}
