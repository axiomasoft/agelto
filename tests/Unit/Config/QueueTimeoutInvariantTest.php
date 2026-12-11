<?php

declare(strict_types=1);

use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Execution\StageQueueMap;
use Proxyma\Domain\Admission\QueueLimits;

test('скачивание и ревалидация имеют Horizon consumer с достаточным timeout', function (): void {
    $route = app(StageQueueMap::class)->forStage(StageCode::Download);
    expect($route->jobTimeout)->toBe(360)->and($route->horizonTimeout)->toBe(380)
        ->and($route->retryAfter)->toBeGreaterThan($route->horizonTimeout)->and($route->leaseSeconds)->toBeGreaterThan($route->retryAfter);
});

test('таймаут каждого horizon-супервизора строго меньше retry_after его connection', function (): void {
    foreach ((array) config('horizon.defaults') as $name => $supervisor) {
        $connection = $supervisor['connection'];
        $retryAfter = (int) config("queue.connections.{$connection}.retry_after");

        expect($supervisor['timeout'])->toBeLessThan(
            $retryAfter,
            "Супервизор \"{$name}\" ({$connection}): timeout={$supervisor['timeout']}s ≥ retry_after={$retryAfter}s — ".
            'Redis сочтёт job осиротевшим и передиспатчит его другому воркеру, пока первый ещё легитимно работает.',
        );
    }
});

test('canonical AI stages share one queue map and preserve slice job supervisor retry and lease ordering', function (): void {
    $map = app(StageQueueMap::class);
    foreach ([StageCode::Screening, StageCode::Extraction] as $stage) {
        $route = $map->forStage($stage);
        expect($route->jobTimeout)->toBeLessThan($route->horizonTimeout)
            ->and($route->horizonTimeout)->toBeLessThan($route->retryAfter)
            ->and($route->retryAfter)->toBeLessThan($route->leaseSeconds)
            ->and($route->queue)->toBe('process-ai');
    }
    expect(config('horizon.defaults'))->not->toHaveKeys(['supervisor-ai-screening', 'supervisor-ai-extraction', 'supervisor-ai-shadow']);
});

test('final Horizon consumers and actual Compose grace match the Process timeout bounds', function (): void {
    $supervisors = config('horizon.defaults');
    expect(array_keys($supervisors))->toEqualCanonicalizing([
        'supervisor-1', 'supervisor-process-listing', 'supervisor-process-acquisition',
        'supervisor-process-download', 'supervisor-process-prepare', 'supervisor-process-ai',
        'supervisor-process-publication',
    ]);
    expect(config('queue.connections'))->not->toHaveKeys(['redis_prepare', 'redis_crawl_long']);
    foreach (['docker-compose.yml', 'docker-compose.prod.yml'] as $path) {
        $compose = file_get_contents(base_path($path));
        expect($compose)->toContain('450s')->not->toContain('4200s');
    }
    expect(collect($supervisors)->max('timeout'))->toBeLessThan(450);

});

test('config/proxyma.php и config/llm.php не читают env(APP_ENV)/env(HORIZON_ROLE) и согласуют лимиты Horizon/ticketTtlMs', function (): void {
    $proxymaSource = file_get_contents(base_path('config/proxyma.php'));
    $llmSource = file_get_contents(base_path('config/llm.php'));

    expect($proxymaSource)->toBeString()
        ->not->toContain("env('APP_ENV')", "env('HORIZON_ROLE')")
        ->and($llmSource)->toBeString()
        ->not->toContain("env('APP_ENV')", "env('HORIZON_ROLE')")
        ->and(config('proxyma.queue.ticketTtlMs'))->toBeInt()->toBe(60_000)
        // The pinned Proxyma exposes its hard cap only through QueueLimits validation, so construct it.
        ->and(new QueueLimits(ticketTtlMs: config('proxyma.queue.ticketTtlMs')))->toBeInstanceOf(QueueLimits::class)
        ->and(config('llm.local_route_timeout_ms'))->toBe(180_000)
        ->and(config('horizon.environments.local-core.supervisor-process-ai.maxProcesses'))->toBeLessThanOrEqual(24)
        ->and(config('horizon.environments.prepare.supervisor-process-prepare.maxProcesses'))->toBeLessThanOrEqual(4);
});
