<?php

declare(strict_types=1);

use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\File;

test('routes/console.php регистрирует задачи этапа P2.3 и единый слот очистки с защитой от перекрытия', function (): void {
    $schedule = app(Schedule::class);
    $before = count($schedule->events());

    require base_path('routes/console.php');

    $events = collect(array_slice($schedule->events(), $before));

    $expectations = [
        'llm:agenthub:sync' => '* * * * *',
        'llm:billing:sync' => '0 * * * *',
        'cleanup:run --due --apply' => '* * * * *',
        'horizon:snapshot' => '*/5 * * * *',
        'process:platform-readiness eis' => '0 0 * * 0',
    ];

    foreach (['process:retention', 'documents:purge-temp', 'documents:blobs:gc', 'documents:representations:gc', 'proxyma:prune', 'ai:caches prune'] as $old) {
        expect($events->contains(fn (Event $event): bool => str_contains((string) $event->command, $old)))->toBeFalse();
    }

    foreach ($expectations as $command => $expectedExpression) {
        $event = $events->first(
            static fn (Event $item): bool => str_contains((string) $item->command, $command),
        );

        expect($event)->toBeInstanceOf(Event::class, "Scheduled command missing: {$command}")
            ->and($event->expression)->toBe($expectedExpression, "Unexpected cron for {$command}")
            ->and($event->withoutOverlapping)->toBeTrue("withoutOverlapping missing for {$command}");
    }
});

test('routes/console.php не регистрирует одну и ту же команду дважды', function (): void {
    $schedule = app(Schedule::class);
    $before = count($schedule->events());

    require base_path('routes/console.php');

    $commands = collect(array_slice($schedule->events(), $before))
        ->map(static fn (Event $event): string => (string) ($event->command ?? $event->description))
        ->filter(static fn (string $command): bool => $command !== '')
        ->values();

    expect($commands->duplicates()->all())->toBe([]);
});

test('llm:billing:sync корректно завершается без OPENAI_ADMIN_KEY и валидирует --days', function (): void {
    config(['llm.credentials.openai_admin' => '']);

    $this->artisan('llm:billing:sync')->assertExitCode(0);
    $this->artisan('llm:billing:sync', ['--days' => '0'])->assertExitCode(2);
});

test('documents:purge-temp очищает устаревшие временные файлы и каталоги конвейера', function (): void {
    $previousDirectory = config('documents.temporary_directory');
    $privateRoot = rtrim(sys_get_temp_dir(), '/').'/agelto-p23-purge-'.bin2hex(random_bytes(6));
    config(['documents.temporary_directory' => $privateRoot]);

    $staleFile = PipelineTemporaryFile::create('tool_ctl_old_', 'tmp');
    $freshFile = PipelineTemporaryFile::create('tool_ctl_fresh_', 'tmp');
    $staleDir = PipelineTemporaryFile::createDirectory('tool_ctl_dir_');

    touch($staleFile, time() - 7200);
    touch($staleDir, time() - 7200);

    try {
        $this->artisan('documents:purge-temp', ['--seconds' => '60'])
            ->expectsOutputToContain('2')
            ->assertExitCode(0);

        expect(is_file($staleFile))->toBeFalse()
            ->and(is_dir($staleDir))->toBeFalse()
            ->and(is_file($freshFile))->toBeTrue();
    } finally {
        @unlink($freshFile);
        File::deleteDirectory($privateRoot);
        config(['documents.temporary_directory' => $previousDirectory]);
    }
});
