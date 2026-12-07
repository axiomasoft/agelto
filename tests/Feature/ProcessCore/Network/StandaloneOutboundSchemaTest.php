<?php

declare(strict_types=1);

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Services\Procurement\Network\StandaloneOutboundRunner;
use Illuminate\Support\Facades\DB;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\NetworkFixtures;

beforeEach(fn () => NetworkFixtures::platform());

test('bounded standalone operation закрывается finally и сохраняет immutable control closure', function (): void {
    NetworkFixtures::open();
    $runner = app(StandaloneOutboundRunner::class);
    $owner = null;
    expect(function () use ($runner, &$owner): void {
        $runner->run('fixture.call', null, ['acquisition:platform:fixture'], 100, LedgerFixtures::hash('policy'), function (OutboundExecutionContext $context) use (&$owner): never {
            $handle = $context->lease();
            $owner = $handle;
            expect(DB::table('prc_outbound_operation_controls')->where('operation_id', $handle->id->value)->count())->toBe(3);
            throw new RuntimeException('caller failed');
        });
    })->toThrow(RuntimeException::class, 'caller failed');
    expect($owner)->toBeInstanceOf(OutboundOperationHandle::class);
    assert($owner instanceof OutboundOperationHandle);
    expect(DB::table('prc_outbound_operations')->where('id', $owner->id->value)->sole()->state)->toBe('closed');
    expect($runner->renew($owner))->toBeNull();
});

test('expiry переводит просроченную standalone operation в expired идемпотентно', function (): void {
    $owner = NetworkFixtures::open();
    DB::table('prc_outbound_operations')->where('id', $owner->id->value)->update(['lease_until' => DB::raw("clock_timestamp() - interval '1 second'")]);
    expect(app(OutboundOperationRepository::class)->renew($owner, 60))->toBeNull();
    expect(app(StandaloneOutboundRunner::class)->expireStale())->toBe(1)
        ->and(app(StandaloneOutboundRunner::class)->expireStale())->toBe(0);
    $row = DB::table('prc_outbound_operations')->where('id', $owner->id->value)->sole();
    expect($row->state)->toBe('expired')
        ->and($row->finished_at)->not->toBeNull();
});

test('DDL принимает standalone, diagnostic, probe и отвергает невалидные инварианты prc_outbound_operations', function (): void {
    $standalone = NetworkFixtures::open(OutboundOperationKind::Standalone);
    $diagnostic = NetworkFixtures::open(OutboundOperationKind::Diagnostic);
    $probe = NetworkFixtures::open(OutboundOperationKind::Probe);
    expect(DB::table('prc_outbound_operations')->whereIn('id', [$standalone->id->value, $diagnostic->id->value, $probe->id->value])->pluck('kind')->sort()->values()->all())
        ->toBe(['diagnostic', 'probe', 'standalone']);

    // probe требует probe_token, а standalone/diagnostic запрещают probe_token.
    expect(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $standalone->id->value)->update(['probe_token' => LedgerFixtures::uuid()->value])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $probe->id->value)->update(['probe_token' => null])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $standalone->id->value)->update(['state' => 'closed'])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $standalone->id->value)->update(['finished_at' => DB::raw('clock_timestamp()')])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $standalone->id->value)->update(['lease_until' => DB::raw("deadline_at + interval '1 second'")])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operations')->where('id', $standalone->id->value)->update(['adapter_health_epoch' => 1])))->toBe('23514')
        ->and(LedgerFixtures::sqlState(fn () => DB::table('prc_outbound_operation_controls')->insert([
            'operation_id' => LedgerFixtures::uuid()->value,
            'control_scope_id' => DB::table('prc_control_scopes')->firstOrFail()->id,
            'control_version' => 1,
        ])))->toBe('23503');
});

test('observations для standalone operation хранятся без фиктивного ProcessAttempt', function (): void {
    NetworkFixtures::open();
    $observationId = LedgerFixtures::uuid()->value;
    DB::table('prc_observations')->insert([
        'observation_id' => $observationId,
        'request_id' => LedgerFixtures::uuid()->value,
        'attempt_id' => null,
        'kind' => 'standalone.probe',
        'reason_code' => 'ok',
        'input_hash' => DB::raw("decode('".LedgerFixtures::hash('obs')->hex."', 'hex')"),
        'generation' => 1,
        'epochs' => '{}',
        'epochs_schema_version' => 1,
        'occurred_at' => DB::raw('clock_timestamp()'),
    ]);
    expect(DB::table('prc_observations')->where('observation_id', $observationId)->sole()->attempt_id)->toBeNull();
});

pest()->group('network-demand-recovery');
