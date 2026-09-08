<?php

namespace App\Console\Commands;

use App\Enums\RoleEnum;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use App\Models\AssessmentResultRelease;
use App\Actions\Grading\ReleaseAssessmentResult;
use App\Models\User;


#[Signature('results:release-scheduled')]
#[Description('Release scheduled assessment results')]
class ReleaseScheduledResults extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $systemActorId = User::query()
            ->whereHas('roles', fn ($query) => $query->where('name', RoleEnum::SYSTEM_ADMINISTRATOR->value))
            ->value('id');

        if ($systemActorId === null) {
            $this->error('No system administrator user is available to release scheduled results.');
            return self::FAILURE;
        }

        AssessmentResultRelease::query()
            ->where('status', 'pending')
            ->where('release_mode', 'scheduled')
            ->whereNotNull('scheduled_at')
            ->where('scheduled_at', '<=', now())
            ->each(function (
                AssessmentResultRelease $release
            ) use ($systemActorId) {
                app(
                    ReleaseAssessmentResult::class
                )->handle(
                    $release,
                    (string) $systemActorId
                );
            });

        return self::SUCCESS;
    }
}
