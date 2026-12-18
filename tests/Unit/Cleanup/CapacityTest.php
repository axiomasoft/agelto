<?php

declare(strict_types=1);

use App\Repositories\Cleanup\BlobSweep;
use App\Services\Cleanup\CleanupPolicy;
use App\Services\Cleanup\OutboxCatchUp;
use Illuminate\Support\Facades\Cache;

test('доступная мощность семи суток выдерживает приток из снимка даже при пяти процентах пропусков', function (): void {
    $policy = config('cleanup.handlers')['process.outbox'];
    $incoming = 439110;
    $pending = 0;
    for ($day = 1; $day <= 7; $day++) {
        $capacity = 0;
        for ($minute = 1; $minute <= 1440; $minute++) {
            $pending += intdiv($minute * $incoming, 1440) - intdiv(($minute - 1) * $incoming, 1440);
            if ($minute % 20 === 1 || $minute % $policy['interval_minutes'] !== 0) {
                continue;
            }
            $capacity += $policy['batch_limit'];
            $pending = max(0, $pending - $policy['batch_limit']);
        }
        expect($capacity)->toBeGreaterThanOrEqual(1.5 * $incoming)->and($pending)->toBe(0);
    }
});

test('догоняющий режим учитывает пропуски, давление, p95 и свежесть измерений', function (): void {
    $sample = [
        'at' => 100, 'relay_ratio' => 1, 'project_ratio' => 1, 'pressure_ratio' => 0.6,
        'batch_p95_ms' => 100, 'backlog' => 3147092, 'peak_day' => 439110,
        'tick_ratio' => 1, 'vacuum_ok' => true, 'lag_seconds' => 3600,
    ];
    expect(OutboxCatchUp::batch($sample, 100, null))->toBe(1000)
        ->and(OutboxCatchUp::batch(['tick_ratio' => 0.8] + $sample, 100, null))->toBe(1158)
        ->and(OutboxCatchUp::batch(['pressure_ratio' => 1.1] + $sample, 100, 1800))->toBe(900)
        ->and(OutboxCatchUp::batch(['pressure_ratio' => 0.75] + $sample, 100, 500))->toBe(500)
        ->and(OutboxCatchUp::batch($sample, 191, null))->toBe(500);
    foreach (['vacuum_ok' => false, 'batch_p95_ms' => 2001, 'project_ratio' => 1.11, 'relay_ratio' => 1.11, 'lag_seconds' => 119] as $name => $bad) {
        expect(OutboxCatchUp::batch([$name => $bad] + $sample, 100, 1500))->toBe(500);
    }
});

test('пятая часть с округлением вверх оставляет место оригиналам', function (): void {
    expect(BlobSweep::orphanQuota(1, false))->toBe(0)->and(BlobSweep::orphanQuota(1, true))->toBe(1);
    foreach ([2 => 1, 5 => 1, 6 => 2, 99 => 20, 100 => 20] as $limit => $quota) {
        expect(BlobSweep::orphanQuota($limit, false))->toBe($quota);
    }
});

test('временный режим заканчивается в срок, учитывает предыдущую ступень Redis и не переписывает настройки', function (): void {
    $policy = CleanupPolicy::from(config('cleanup.handlers')['process.outbox']);
    $catchUp = app(OutboxCatchUp::class);
    $now = new DateTimeImmutable('2026-12-18T12:00:00Z');
    $until = $now->getTimestamp() + 3600;
    $key = 'cleanup.outbox.batch.'.$until;
    $file = config('testing.temp_root').'/outbox-pressure.json';
    config(['cleanup.outbox_pressure_file' => $file, 'cleanup.outbox_catch_up_until' => $until]);
    expect($catchUp->effective($policy, $now, true)->batch_limit)->toBe(500);
    $sample = [
        'at' => $now->getTimestamp(), 'relay_ratio' => 1, 'project_ratio' => 1, 'pressure_ratio' => 0.6,
        'batch_p95_ms' => 100, 'backlog' => 3147092, 'peak_day' => 439110, 'tick_ratio' => 1,
        'vacuum_ok' => true, 'lag_seconds' => 300,
    ];
    file_put_contents($file, json_encode($sample, JSON_THROW_ON_ERROR));
    expect($catchUp->effective($policy, $now, true)->batch_limit)->toBe(1000)
        ->and(Cache::has($key))->toBeFalse()
        ->and($catchUp->effective($policy, $now, false)->batch_limit)->toBe(1000);
    $sample['pressure_ratio'] = 1.1;
    file_put_contents($file, json_encode($sample, JSON_THROW_ON_ERROR));
    Cache::put($key, '1800');
    expect($catchUp->effective($policy, $now, false)->batch_limit)->toBe(900)
        ->and($catchUp->effective($policy, $now->modify('+1 hour'), false))->toBe($policy)
        ->and($policy->batch_limit)->toBe(500);
});
