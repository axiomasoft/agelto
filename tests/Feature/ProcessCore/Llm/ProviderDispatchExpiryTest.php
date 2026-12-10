<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\AuthorizedProviderOperation;
use App\Enums\Llm\ProviderSendDenial;
use App\Repositories\Llm\Request\RequestRepository;
use App\Services\Llm\Execution\ProviderSendGate;
use App\Services\Llm\Execution\ProviderTransportOutcome;
use App\Services\Llm\Execution\ProviderWireRequest;
use App\Services\Llm\Execution\SendClaimResult;
use App\Services\Llm\Execution\StructuredCallExecutor;
use Illuminate\Support\Facades\DB;
use Proxyma\Application\Admission\ClaimSend;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Domain\Execution\DispatchWindowExpired;
use Proxyma\Domain\Execution\Uuid;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProviderSendFixtures;

pest()->group('analysis-execution', 'provider-send-fencing');

test('истечение окна после commit освобождает финрезерв по точному доказательству Proxyma', function (int $expireAt): void {
    $server = new WireFixture;
    try {
        $fixture = new ProviderSendFixtures($server);
        $attempt = DB::table(PackageSchema::tables()['attempts'])->where('physical_attempt_id', $fixture->operation->physicalCallId);
        $postCommitSamples = 0;
        $clock = static function () use ($attempt, &$postCommitSamples, $expireAt): int {
            if (DB::transactionLevel() === 0 && $attempt->exists() && ++$postCommitSamples >= $expireAt) {
                return hrtime(true) + 600_000_000_000;
            }

            return hrtime(true);
        };
        app()->instance(TransactionCoordinator::class, new TransactionCoordinator(app(ConnectionScope::class), $clock));
        app()->forgetInstance(ClaimSend::class);
        $result = app(StructuredCallExecutor::class)->execute($fixture->operation, $fixture->wire, $fixture->gate());

        expect($result)->toBeInstanceOf(SendClaimResult::class)
            ->and($result->denial)->toBe(ProviderSendDenial::Dependency)
            ->and($attempt->value('dispatch_outcome'))->toBe('not_dispatched')
            ->and($attempt->value('dispatch_refused_at'))->not->toBeNull()
            ->and(app(RequestRepository::class)->get($fixture->operation->physicalCallId)->outcome)->toBe('not_sent')
            ->and(DB::table('llm_budget_reservations')->sole()->settled_amount)->toBe('0.00000000')
            ->and($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
})->with(['activation' => 1, 'consume' => 2]);

test('исключение без подтверждения Proxyma сохраняет неизвестный исход и резерв', function (): void {
    $server = new WireFixture;
    try {
        $fixture = new ProviderSendFixtures($server);
        $gate = new class($fixture->gate()) implements ProviderSendGate
        {
            public function __construct(private ProviderSendGate $inner) {}

            public function claimSend(AuthorizedProviderOperation $operation, ProviderWireRequest $wireRequest): SendClaimResult
            {
                $claim = $this->inner->claimSend($operation, $wireRequest);
                expect($claim->transport)->not->toBeNull();

                throw new DispatchWindowExpired(new Uuid($operation->physicalCallId), 'Missing durable refusal.');
            }

            public function recordTransportOutcome(string $physicalCallId, ProviderTransportOutcome $outcome): void {}
        };
        $result = app(StructuredCallExecutor::class)->execute($fixture->operation, $fixture->wire, $gate);

        expect($result->denial)->toBe(ProviderSendDenial::PolicyReview)
            ->and(app(RequestRepository::class)->get($fixture->operation->physicalCallId)->outcome)->toBe('unknown')
            ->and(DB::table('llm_budget_reservations')->sole()->state)->toBe('reserved');
    } finally {
        $server->stop();
    }
});
