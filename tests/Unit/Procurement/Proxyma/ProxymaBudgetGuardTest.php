<?php

declare(strict_types=1);

use App\Services\Procurement\Proxyma\Budget\ProxymaBudgetGuard;

test('ProxymaBudgetGuard различает локальные сервисы и внешние площадки', function (): void {
    expect(ProxymaBudgetGuard::isLocalScope('egress-origin:pool:default:http://172.20.0.1:8095'))->toBeTrue();
    expect(ProxymaBudgetGuard::isLocalScope('origin:http://127.0.0.1:8095'))->toBeTrue();
    expect(ProxymaBudgetGuard::isLocalScope('origin:http://agenthub-server:8080'))->toBeTrue();
    expect(ProxymaBudgetGuard::isLocalScope('route-origin:abc:https://zakupki.gov.ru'))->toBeFalse();
    expect(ProxymaBudgetGuard::originScopeKeyFor('egress-origin:pool:default:http://172.20.0.1:8095'))
        ->toBe('origin:http://172.20.0.1:8095');
});

test('ProxymaBudgetGuard блокирует локальный egress-origin строже origin и ниже max_concurrency', function (): void {
    $guard = new ProxymaBudgetGuard;
    $origin = ['emission_interval_us' => 250_000, 'burst' => 8, 'max_inflight' => 8];

    // Реальный инцидент: 4_000_000 us, burst=1, max_inflight=1 на локальном AgentHub
    $errors = $guard->validate(
        scopeKey: 'egress-origin:pool:default:http://172.20.0.1:8095',
        emissionIntervalUs: 4_000_000,
        burst: 1,
        maxInflight: 1,
        originBudget: $origin,
        accountMaxConcurrency: 8,
    );

    expect($errors)->not->toBeEmpty();
    expect(implode("\n", $errors))->toContain('строже origin');
    expect(implode("\n", $errors))->toContain('max_concurrency аккаунтов=8');
});

test('ProxymaBudgetGuard пропускает согласованный локальный пресет agenthub-local', function (): void {
    $guard = new ProxymaBudgetGuard;
    $preset = $guard->preset('agenthub-local', accountMaxConcurrency: 12);
    $origin = [
        'emission_interval_us' => $preset['emission_interval_us'],
        'burst' => $preset['burst'],
        'max_inflight' => $preset['max_inflight'],
    ];

    $errors = $guard->validate(
        scopeKey: 'egress-origin:pool:default:http://172.20.0.1:8095',
        emissionIntervalUs: $preset['emission_interval_us'],
        burst: $preset['burst'],
        maxInflight: $preset['max_inflight'],
        originBudget: $origin,
        accountMaxConcurrency: 12,
    );

    expect($errors)->toBe([]);
    expect($preset['max_inflight'])->toBeGreaterThanOrEqual(12);
});

test('ProxymaBudgetGuard защищает внешнюю площадку ЕИС от бана и удушения прогона', function (): void {
    $guard = new ProxymaBudgetGuard;
    $origin = ['emission_interval_us' => 1_000_000, 'burst' => 4, 'max_inflight' => 8];

    // Слишком агрессивный (риск бана)
    $tooFast = $guard->validate(
        scopeKey: 'route-origin:r1:https://zakupki.gov.ru',
        emissionIntervalUs: 100_000,
        burst: 10,
        maxInflight: 12,
        originBudget: $origin,
    );
    expect($tooFast)->not->toBeEmpty();

    // Слишком медленный (удушение прогона)
    $tooSlow = $guard->validate(
        scopeKey: 'route-origin:r1:https://zakupki.gov.ru',
        emissionIntervalUs: 30_000_000,
        burst: 1,
        maxInflight: 1,
        originBudget: $origin,
    );
    expect($tooSlow)->not->toBeEmpty();

    // Безопасный сбалансированный пресет
    $balanced = $guard->preset('eis-download-balanced');
    $valid = $guard->validate(
        scopeKey: 'route-origin:r1:https://zakupki.gov.ru',
        emissionIntervalUs: $balanced['emission_interval_us'],
        burst: $balanced['burst'],
        maxInflight: $balanced['max_inflight'],
        originBudget: $origin,
    );
    expect($valid)->toBe([]);
});

test('пресеты отражают 1:10 баланс: конвейер документов кратно производительнее сбора карточек', function (): void {
    $guard = new ProxymaBudgetGuard;
    $detail = $guard->preset('eis-detail-safe');
    $download = $guard->preset('eis-download-balanced');
    $agenthub = $guard->preset('agenthub-local');

    expect($download['max_inflight'])->toBeGreaterThanOrEqual($detail['max_inflight'] * 3);
    expect($download['emission_interval_us'])->toBeLessThan($detail['emission_interval_us']);
    expect($agenthub['max_inflight'])->toBeGreaterThanOrEqual($download['max_inflight'] * 2);
    expect($agenthub['emission_interval_us'])->toBeLessThan($download['emission_interval_us']);
});
