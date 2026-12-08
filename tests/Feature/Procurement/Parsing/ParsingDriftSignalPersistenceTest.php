<?php

declare(strict_types=1);

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Enums\Procurement\Parsing\DriftSeverity;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Repositories\Procurement\Parsing\ParsingDriftSignalRepository;
use App\Services\Procurement\Platform\Contracts\DriftCollector;

test('LoggingDriftCollector сохраняет агрегированные сигналы дрейфа для панели с дневной дедупликацией и TTL', function (): void {
    $repo = app(ParsingDriftSignalRepository::class);
    $collector = app(DriftCollector::class);

    $signal = new DriftSignal(
        signalCode: 'selector_miss',
        stage: StageCode::Detail,
        fieldOrSelector: '.price-block',
        expected: 'non-empty price',
        actual: 'empty',
        severity: DriftSeverity::Warning,
    );

    $collector->record($signal);

    // Повторный разбор (новый экземпляр коллектора) увеличивает счётчик occurrences, не плодя дубликаты.
    $secondCollector = app(DriftCollector::class);
    $secondCollector->record(new DriftSignal(
        signalCode: 'selector_miss',
        stage: StageCode::Detail,
        fieldOrSelector: '.price-block',
        expected: 'non-empty price',
        actual: 'missing',
        severity: DriftSeverity::Critical,
    ));

    $recent = $repo->recent(limit: 10);
    expect($recent)->toHaveCount(1)
        ->and($recent[0]['signal_code'])->toBe('selector_miss')
        ->and($recent[0]['occurrences'])->toBe(2)
        ->and($recent[0]['severity'])->toBe('critical')
        ->and($recent[0]['actual'])->toBe('missing');

    // Очистка просроченных записей по TTL.
    $repo->record(
        new DriftSignal('old_drift', StageCode::Listing, '.legacy'),
        at: now()->subDays(40),
        ttlDays: 30,
    );
    expect($repo->pruneExpired(now()))->toBe(1)
        ->and($repo->recent(limit: 10))->toHaveCount(1);
});
