<?php

use App\Jobs\EvaluateSmartGroupsDaily;
use App\Jobs\RecordQueueWorkerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::job(new EvaluateSmartGroupsDaily)->daily();
Schedule::job(new RecordQueueWorkerHeartbeat)->everyMinute();

Schedule::command('results:release-scheduled')->everyMinute();
Schedule::command('assessments:expire-attempts')->everyMinute();
