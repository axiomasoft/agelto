<?php

declare(strict_types=1);

use App\Services\Health\ApplicationReadiness;
use Illuminate\Support\Facades\Schedule;

// Local manual runs only. No automatic acquisition, external sync or cleanup.
Schedule::call(ApplicationReadiness::recordSchedulerHeartbeat(...))->everyMinute();
Schedule::command('horizon:snapshot')->everyFiveMinutes()->withoutOverlapping(5);
