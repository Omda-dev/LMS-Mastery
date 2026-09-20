<?php

namespace App\Console\Commands;

use App\Support\AiServiceAccount;
use Database\Seeders\AiServiceUserSeeder;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('ai:issue-token {--fresh : Revoke existing ai-service tokens before issuing a new one}')]
#[Description('Issue a Sanctum API token for the AI service account (ability: smart-group:propose)')]
class IssueAiServiceToken extends Command
{
    public function handle(): int
    {
        $user = AiServiceAccount::user();

        if (! $user) {
            $this->warn('AI service account is missing; creating it now.');
            (new AiServiceUserSeeder)->setContainer($this->laravel)->run();
            $user = AiServiceAccount::userOrFail();
        }

        if ($this->option('fresh')) {
            $revoked = $user->tokens()->where('name', AiServiceAccount::TOKEN_NAME)->delete();
            $this->info("Revoked {$revoked} existing token(s).");
        }

        $token = $user->createToken(
            AiServiceAccount::TOKEN_NAME,
            [
                AiServiceAccount::ABILITY_PROPOSE_SMART_GROUP,
                AiServiceAccount::ABILITY_SUBMIT_PRACTICE_EXAM,
                AiServiceAccount::ABILITY_SUBMIT_DAILY_PLAN,
            ],
        )->plainTextToken;

        $this->newLine();
        $this->info('AI service token issued. Store it in the AI service configuration (shown once):');
        $this->newLine();
        $this->line($token);
        $this->newLine();

        return self::SUCCESS;
    }
}
