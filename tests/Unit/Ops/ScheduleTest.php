<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;

it('registers independent single-server background jobs without querying storage', function (): void {
    $schedule = app(Schedule::class);
    $start = count($schedule->events());
    DB::enableQueryLog();
    require base_path('routes/console.php');
    expect(DB::getQueryLog())->toBe([]);
    $events = collect(array_slice($schedule->events(), $start));
    foreach (['ops:supervise --due', 'ops:deliver'] as $command) {
        $event = $events->sole(fn ($job) => str_contains((string) $job->command, $command));
        expect($event->expression)->toBe('* * * * *')
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and($event->expiresAt)->toBe(2)
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->runInBackground)->toBeTrue();
    }
});
