<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Extraction\ExtractionProgress;
use App\Dto\Procurement\Ai\Screening\ScreeningProgress;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportBlocked;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Enums\Procurement\Network\NetworkBlockedReason;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Exceptions\Procurement\Ai\AnalysisSendDenied;
use App\Services\Procurement\Extraction\Provider\AnalysisCallCoordinator;
use App\Services\Procurement\Extraction\Provider\AnalysisSendPolicy;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use ControLlm\Application\Execution\SendClaimResult;
use ControLlm\Application\Execution\StructuredCallExecutor;
use ControLlm\Domain\Enums\ProviderSendDenial;
use ControLlm\Errors\OperationDenied;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Assert;
use Proxyma\Application\Admission\TransactionCoordinator;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Infrastructure\Database\ConnectionScope;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProviderSendFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

pest()->group('analysis-execution', 'provider-send-fencing');

test('истечение окна при активации Proxyma после commit откладывает обе стадии только при доказанном отказе', function (bool $late): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        app()->instance(TransactionCoordinator::class, new TransactionCoordinator(
            app(ConnectionScope::class),
            static function () use ($late): int {
                if (DB::transactionLevel() === 0 && DB::table('pxm_attempts')->where('status', 'authorized')->exists()) {
                    return $late ? PHP_INT_MAX : throw new LogicException('unexpected activation fault');
                }

                return (int) hrtime(true);
            },
        ));
        $send = fn () => app(StructuredCallExecutor::class)->execute($f->operation, $f->wire, $f->gate());
        if (! $late) {
            expect($send)->toThrow(LogicException::class, 'unexpected activation fault')
                ->and(DB::table('llm_budget_reservations')->soleValue('state'))->toBe('reserved')
                ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBeNull()
                ->and($server->receipts())->toBe([]);

            return;
        }

        $claim = $send();
        Assert::assertInstanceOf(SendClaimResult::class, $claim);
        expect($claim->denial)->toBe(ProviderSendDenial::Dependency)
            ->and(DB::table('pxm_attempts')->soleValue('dispatch_outcome'))->toBe('not_dispatched')
            ->and(DB::table('pxm_budgets')->sum('inflight'))->toBe(0)
            ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBe('not_sent')
            ->and(DB::table('llm_budget_reservations')->soleValue('settled_amount'))->toBe('0.00000000')
            ->and($server->receipts())->toBe([]);
        foreach ([new ScreeningProgress, new ExtractionProgress] as $progress) {
            $outcome = app(AnalysisSendPolicy::class)->outcome(new AnalysisSendDenied($claim), $progress);
            Assert::assertInstanceOf(StageDeferred::class, $outcome);
            expect($outcome->reason->value)->toBe('provider_unavailable');
        }
    } finally {
        $server->stop();
    }
})->with(['expired' => true, 'unrelated fault' => false]);

test('отказ финальной проверки Proxyma откатывает claim и откладывает отправку', function (): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        DB::listen(static function (QueryExecuted $query): void {
            if (str_contains($query->sql, "SET state='authorized', authorized_at=")) {
                throw new AdmissionRejected('final_send_cas_denied');
            }
        });
        $claim = $f->gate()->claimSend($f->operation, $f->wire);
        expect($claim->denial)->toBe(ProviderSendDenial::Dependency)
            ->and(DB::table('llm_provider_calls')->soleValue('send_claimed_at'))->toBeNull()
            ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBe('not_sent')
            ->and(DB::table('pxm_permits')->soleValue('state'))->toBe('cancelled_before_send')
            ->and($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
});

test('повтор после обрыва до claim закрывает только неиспользованную авторизацию', function (bool $claimed): void {
    $server = new WireFixture;
    try {
        $f = new ProviderSendFixtures($server);
        $retry = fn () => app(AnalysisCallCoordinator::class)->pinKnownRetry($f->lease, $f->operation);
        if ($claimed) {
            expect($f->gate()->claimSend($f->operation, $f->wire)->transport)->not->toBeNull()
                ->and($retry)->toThrow(OperationDenied::class, 'unsafe_provider_retry')
                ->and(DB::table('llm_budget_reservations')->soleValue('state'))->toBe('reserved');
        } else {
            expect($retry())->toBeNull()
                ->and(DB::table('llm_provider_calls')->soleValue('outcome'))->toBe('not_sent')
                ->and(DB::table('llm_budget_reservations')->soleValue('settled_amount'))->toBe('0.00000000');
        }
        expect($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
})->with(['unclaimed' => false, 'claimed' => true]);

test('недоступный журнал network не меняет исход проверки перед GET', function (string $reason): void {
    ProxymaFixtures::clean();
    $wire = new WireFixture;
    $path = config()->string('testing.log_root').'/network-'.bin2hex(random_bytes(6));
    $unwritable = $path.'-'.date('Y-m-d').'.log';
    mkdir($unwritable);
    try {
        $f = new PermitFixtures($wire);
        ProxymaCallerFixtures::install($wire);
        $context = $f->context();
        DB::table('prc_outbound_operations')->where('id', $context->lease()->id->value)
            ->update(['platform_id' => DB::table('prc_source_targets')->where('id', $f->target->value)->value('platform_id')]);
        config(['logging.channels.network.path' => $path.'.log', 'logging.channels.network.level' => 'warning']);
        Log::forgetChannel('network');
        DB::listen(static function (QueryExecuted $query) use ($reason): void {
            if (str_contains($query->sql, "SET state='authorized', authorized_at=")) {
                throw new AdmissionRejected($reason);
            }
        });

        $outcome = app(CallerOutbound::class)->execute($f->plan(), $context, $f->gate(), $wire->policy(), new TransferBudget(262144, 262144));
        if ($reason === 'final_send_cas_denied') {
            Assert::assertInstanceOf(TransportDeferred::class, $outcome);
            expect($outcome->reason)->toBe(NetworkDeferralReason::DependencyUnavailable);
        } else {
            Assert::assertInstanceOf(TransportBlocked::class, $outcome);
            expect($outcome->reason)->toBe(NetworkBlockedReason::ConfigurationHold);
        }
        expect(DB::table('pxm_permits')->soleValue('state'))->toBe('cancelled_before_send')
            ->and($wire->receipts())->toBeEmpty();
    } finally {
        rmdir($unwritable);
        $wire->stop();
        ProxymaFixtures::clean();
    }
})->with(['final_send_cas_denied', 'configuration_hold']);
