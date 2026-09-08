<?php

namespace App\Console\Commands;

use App\Actions\Groups\EvaluateSmartGroup;
use App\Jobs\EvaluateSmartGroupsDaily;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('smart-groups:evaluate')]
#[Description('Evaluate active smart groups (manual trigger; scheduled via EvaluateSmartGroupsDaily)')]
class EvaluateSmartGroups extends Command
{
    public function handle(EvaluateSmartGroupsDaily $job, EvaluateSmartGroup $evaluator): int
    {
        $this->info('Evaluating active smart groups...');
        $job->handle($evaluator);
        $this->info('Smart group evaluation complete.');

        return self::SUCCESS;
    }
}
