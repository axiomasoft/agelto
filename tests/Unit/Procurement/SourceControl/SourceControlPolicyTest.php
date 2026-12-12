<?php

declare(strict_types=1);

use App\Services\Procurement\Network\OutboundPolicy;
use Illuminate\Config\Repository;

/** Historical scenario identities; canonical policy replaces retired crawler.source_control. */
function sourceControlConfig(): array
{
    return require base_path('config/outbound.php');
}

test('ошибка конфига валит разбор с адресом ошибки', function (Closure $break, string $message): void {
    $config = sourceControlConfig();
    $break($config);
    expect(fn () => new OutboundPolicy(new Repository(['outbound' => $config])))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'нет ключа standalone_operation' => [function (array &$c): void {
        unset($c['standalone_operation']['lease_seconds']);
    }, 'outbound.standalone_operation'],
    'опечатка в standalone_operation' => [function (array &$c): void {
        $c['standalone_operation']['lease_second'] = 60;
    }, 'outbound.standalone_operation'],
    'строка вместо числа' => [function (array &$c): void {
        $c['standalone_operation']['lease_seconds'] = '60';
    }, 'outbound.standalone_operation.lease_seconds'],
    'нет этапа' => [function (array &$c): void {
        unset($c['routing']['provider_profile']);
    }, 'outbound.routing'],
    'лишний этап' => [function (array &$c): void {
        $c['routing']['unknown_profile'] = 'x';
    }, 'outbound.routing'],
    'порог 0' => [function (array &$c): void {
        $c['origin_budget']['rate_per_minute'] = 0;
    }, 'outbound.origin_budget.rate_per_minute'],
    'lease больше deadline' => [function (array &$c): void {
        $c['standalone_operation']['lease_seconds'] = $c['standalone_operation']['max_deadline_seconds'] + 1;
    }, 'outbound.standalone_operation.lease_seconds'],
    'статус-строка' => [function (array &$c): void {
        $c['scheduling']['status_capacity_percent'] = '30';
    }, 'outbound.scheduling.status_capacity_percent'],
    'не статус' => [function (array &$c): void {
        $c['scheduling']['status_capacity_percent'] = 101;
    }, 'outbound.scheduling.status_capacity_percent'],
]);

test('политика отказов адаптера отвергает неполные, ошибочные и нетипизированные параметры', function (): void {
    $config = sourceControlConfig();
    unset($config['adapter_health']['input_layout_attempts']);
    expect(fn () => new OutboundPolicy(new Repository(['outbound' => $config])))
        ->toThrow(InvalidArgumentException::class, 'outbound.adapter_health');

    $config['adapter_health']['input_layout_attempt'] = 1;
    expect(fn () => new OutboundPolicy(new Repository(['outbound' => $config])))
        ->toThrow(InvalidArgumentException::class, 'outbound.adapter_health');

    $config = sourceControlConfig();
    $config['adapter_health']['input_fault_attempts'] = '1';
    expect(fn () => new OutboundPolicy(new Repository(['outbound' => $config])))
        ->toThrow(InvalidArgumentException::class, 'outbound.adapter_health.input_fault_attempts');
});
