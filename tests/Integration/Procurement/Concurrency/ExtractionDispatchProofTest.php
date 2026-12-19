<?php

declare(strict_types=1);

use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Process\Daemons\RecoveryReconciler;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use ControLlm\ProxymaBridge\Proof\ProxymaDispatchProofVerifier;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Contracts\Execution\AttemptProofQueries;
use Proxyma\Domain\Execution\AuthorizedWireRequest;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProviderSendFixtures;

pest()->group('analysis-execution', 'provider-send-fencing');

beforeEach(function (): void {
    $this->server = new WireFixture;
});

afterEach(function (): void {
    $this->server->stop();
});

test('extraction не возвращает резерв без подтверждения своего отказа', function (string $case): void {
    $f = new ProviderSendFixtures($this->server, extraction: true);
    if ($case === 'partial') {
        touch($this->server->root.'/drop-after-first-byte');
        app(StructuredCallExecutor::class)->execute($f->operation, $f->wire, $f->gate());
        $receipt = $this->server->receipts()[0];
        expect($receipt['received'])->toBe(1)->and($receipt['expected'])->toBeGreaterThan(1);
    } else {
        $proofs = Mockery::mock(AttemptProofQueries::class);
        $proofs->shouldReceive('isDispatchRefusedNotSent')->once()->andReturnFalse();
        app()->instance(ProxymaDispatchProofVerifier::class,
            new ProxymaDispatchProofVerifier($proofs));
        app()->instance(TransactionCoordinator::class, new TransactionCoordinator(app(ConnectionScope::class),
            static fn (): int => DB::transactionLevel() === 0 && DB::table('pxm_attempts')->where('status', 'authorized')->exists()
                ? PHP_INT_MAX : (int) hrtime(true)));
        expect(fn () => $f->gate()->claimSend($f->operation, $f->wire))->toThrow(LogicException::class, 'expired');
    }
    $posts = $case === 'partial' ? 1 : 0;
    expect($this->server->receipts())->toHaveCount($posts)
        ->and(DB::table('llm_budget_reservations')->soleValue('state'))->toBe('reserved');
    expect(fn () => app(AnalysisCallCoordinator::class)->pinKnownRetry($f->lease, $f->operation))
        ->toThrow(OperationDenied::class, 'unsafe_provider_retry');
    FinalizeFixtures::expire($f->work, 600);
    expect(app(RecoveryReconciler::class)->recoverExpiredRunning())->toBe(1)
        ->and(app(RequestRepository::class)->get($f->operation->physicalCallId)->requestState)->toBe('unknown')
        ->and(DB::table('llm_budget_reservations')->soleValue('state'))->toBe('reserved')
        ->and($this->server->receipts())->toHaveCount($posts);
})->with(['partial', 'missing proof']);

test('активация extraction допускает точную границу и отклоняет следующую наносекунду', function (int $offset): void {
    $fixture = new ProviderSendFixtures($this->server, extraction: true);
    $sampled = false;
    $clock = static function () use ($offset, &$sampled): int {
        // Only the activation frame has both the sealed deadline and the transaction sample.
        foreach (debug_backtrace(0, 6) as $frame) {
            if (($frame['class'] ?? null) === AuthorizedWireRequest::class && $frame['function'] === 'activate') {
                [$candidate, , , $wire, $snapshot] = $frame['args'];
                $sampled = true;

                return min($snapshot->latestStartMonotonicNs, $candidate->conservativeLatestStartNs($wire->timeouts->totalWithCleanupMarginNs())) + $offset;
            }
        }

        return (int) hrtime(true);
    };
    app()->instance(TransactionCoordinator::class, new TransactionCoordinator(app(ConnectionScope::class), $clock));
    $claim = $fixture->gate()->claimSend($fixture->operation, $fixture->wire);
    expect($sampled)->toBeTrue()->and($this->server->receipts())->toBeEmpty();
    if ($offset === 0) {
        expect($claim->transport)->not->toBeNull()
            ->and(DB::table('llm_budget_reservations')->soleValue('state'))->toBe('reserved');
    } else {
        expect($claim->transport)->toBeNull()
            ->and(DB::table('pxm_attempts')->soleValue('dispatch_outcome'))->toBe('not_dispatched')
            ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBe('not_sent');
    }
})->with([0, 1]);
