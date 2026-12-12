<?php

declare(strict_types=1);

use ControLlm\Application\Execution\ProviderFailureFacts;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Domain\Enums\ProviderTransportFailure;

test('в журнал не попадают ключ, текст запроса и тело отказа', function (): void {
    $outcome = new ProviderTransportOutcome('call', 429, '{"error":{"code":"insufficient_quota","message":"Bearer SECRET","type":"rate_limit"}}', null);
    expect(ProviderFailureFacts::facts($outcome))->toBe([
        'failure_code' => 'insufficient_quota', 'provider_code' => 'insufficient_quota', 'provider_type' => 'rate_limit',
    ]);
});

test('фаза таймаута опирается на измеренные этапы соединения', function (?array $stats, string $phase): void {
    $outcome = new ProviderTransportOutcome('call', null, null, ProviderTransportFailure::Timeout, stats: $stats);
    expect(ProviderFailureFacts::facts($outcome))->toBe(['failure_code' => 'timeout', 'timeout_phase' => $phase]);
})->with([[null, 'unknown'], [['connect_time' => 0], 'connect'], [['connect_time' => 0.1], 'tls'], [['appconnect_time' => 0.2], 'response']]);
