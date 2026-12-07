<?php

declare(strict_types=1);

use App\Dto\Procurement\Acquisition\Fetch\FetchItemRejected;
use App\Dto\Procurement\Acquisition\Fetch\ProcurementSummaries;
use App\Dto\Procurement\Acquisition\Listing\ListingFetched;
use App\Dto\Procurement\Acquisition\Listing\ListingPage;
use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportDeferred;
use App\Dto\Procurement\Platform\Diagnostics\ResponseAssessment;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Enums\Procurement\Network\AdapterVerdict;
use App\Enums\Procurement\Network\NetworkDeferralReason;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Enums\Procurement\Platform\Completeness;
use App\Enums\Procurement\Platform\FailureScope;
use App\Enums\Procurement\Platform\TerminalProof;
use App\Enums\Procurement\Process\Outcomes\Dependency;
use App\Enums\Procurement\Process\Outcomes\ItemFailureReason;
use App\Exceptions\Procurement\Process\DependencyUnavailable;
use App\Services\Platforms\Eis\EisDefaultParsingRules;
use App\Services\Procurement\Acquisition\Diagnostics\AcquisitionAssessment;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Caller\RuntimeCaller;
use App\Support\Time\Monotonic;
use Closure;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\DB;
use Laravel\Pulse\Recorders\SlowOutgoingRequests;
use Proxyma\Domain\Admission\AdmissionRejected;
use Proxyma\Domain\Policy\TenantKey;
use Proxyma\Infrastructure\Database\PackageSchema;
use RuntimeException;
use Tests\Support\ProcessCore\ContractFixtures;
use Tests\Support\ProcessCore\FixtureStageResult;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\ProcessCore\ProxymaFixtures;

test('CallerOutbound переводит AdmissionRejected probe при открытом pxm_route_health в TransportDeferred(TargetCooldown)', function (): void {
    ProxymaFixtures::clean();
    $wire = new WireFixture;

    try {
        $f = new PermitFixtures($wire);
        ProxymaCallerFixtures::install($wire);
        $context = $f->context();

        $tables = PackageSchema::tables();
        DB::table($tables['route_target_health'])->updateOrInsert(
            ['tenant_key' => TenantKey::SYSTEM, 'route_id' => $f->route->routeId->value, 'target_id' => $f->target->value],
            [
                'state' => 'closed',
                'updated_at' => DB::raw('clock_timestamp()'),
            ],
        );
        DB::table($tables['route_health'])->updateOrInsert(
            ['tenant_key' => TenantKey::SYSTEM, 'route_id' => $f->route->routeId->value],
            [
                'state' => 'open',
                'reason_code' => 'route_cooldown',
                'open_until' => DB::raw("clock_timestamp() + interval '45 seconds'"),
                'updated_at' => DB::raw('clock_timestamp()'),
            ],
        );

        app()->instance(RuntimeCaller::class, new class
        {
            public function run(OutboundRequestPlan $plan, ExecutionContext|OutboundExecutionContext $context, Closure $send): never
            {
                throw new AdmissionRejected('probe_not_due');
            }
        });

        $result = app(CallerOutbound::class)->execute(
            $f->plan(),
            $context,
            ProxymaCallerFixtures::gate($f->route->routeId->value),
            $wire->policy(),
            new TransferBudget(262144, 262144),
        );

        expect($result)->toBeInstanceOf(TransportDeferred::class);
        if ($result instanceof TransportDeferred) {
            expect($result->reason)->toBe(NetworkDeferralReason::TargetCooldown);
        }
        expect($wire->receipts())->toBe([]);
    } finally {
        $wire->stop();
        ProxymaFixtures::clean();
    }
});

test('AcquisitionAssessment не переводит FailureScope::Origin в ContractFailure адаптера', function (): void {
    $assessment = new AcquisitionAssessment;
    $originInvalid = new ResponseAssessment(
        Completeness::Partial,
        AssessmentReason::InvalidResponse,
        ContentHash::of('body'),
        failureScope: FailureScope::Origin,
    );
    $contract = ContentHash::of('contract');
    $stageResult = new StageSucceeded(new FixtureStageResult(ContractFixtures::artifact()));

    $listingPage = new ListingPage(
        new ProcurementSummaries([]),
        0,
        $originInvalid,
        TerminalProof::None,
        null,
    );
    $assessment->observe(new ListingFetched($listingPage));

    expect($assessment->inspection($stageResult, $contract)->verdict)->toBe(AdapterVerdict::Accepted);

    $adapterFailure = new ResponseAssessment(
        Completeness::Partial,
        AssessmentReason::SchemaMismatch,
        ContentHash::of('schema'),
        failureScope: FailureScope::Adapter,
    );
    $assessment->observe(new FetchItemRejected(ItemFailureReason::ContractRejected, $adapterFailure));

    expect($assessment->inspection($stageResult, $contract)->verdict)->toBe(AdapterVerdict::ContractFailure);
});

test('EIS parsing rules распознают Anubis, transient HTTP и HTML ошибки без ложного постоянного отказа', function (): void {
    expect(EisDefaultParsingRules::TRANSIENT_HTTP_STATUSES)->toContain(502, 503, 504)
        ->and(EisDefaultParsingRules::isAnubisHtml('<html><script id="anubis_challenge">test</script></html>'))->toBeTrue()
        ->and(EisDefaultParsingRules::isTransientErrorHtml('<html><body><h1>Произошла ошибка при обработке запроса</h1></body></html>'))->toBeTrue()
        ->and(EisDefaultParsingRules::matchesNotFoundMarkers('<html><body>Закупка не найдена в реестре</body></html>', ['не найдена']))->toBeTrue();
});

test('ProcessLog и DependencyUnavailable принимают строго типизированный Dependency enum', function (): void {
    $err = new RuntimeException('storage timeout');
    $exception = new DependencyUnavailable(Dependency::Storage, $err);
    ProcessLog::dependencyUnavailable(Dependency::Converter, $err);

    expect($exception->dependency)->toBe(Dependency::Storage);
});

test('Horizon и Pulse требуют AuthenticateSession и маскируют query string в SlowOutgoingRequests', function (): void {
    $horizonMw = config('horizon.middleware');
    $pulseMw = config('pulse.middleware');
    $groups = config('pulse.recorders.'.SlowOutgoingRequests::class.'.groups');

    expect($horizonMw)->toBeArray()->toContain(AuthenticateSession::class)
        ->and($pulseMw)->toBeArray()->toContain(AuthenticateSession::class)
        ->and($groups)->toBeArray()->toHaveKey('#^([^?]+)\?.*$#');
});

test('tool_supervisor.py блокирует чтение /proc/<ppid>/environ когда Landlock активен в ядре', function (): void {
    if (PHP_OS_FAMILY !== 'Linux') {
        $this->markTestSkipped('Linux only.');
    }

    $dir = storage_path('app/testing/supervisor-audit-'.bin2hex(random_bytes(6)));
    mkdir($dir, 0700, true);
    $probe = $dir.'/probe.py';
    file_put_contents($probe, <<<'PY'
import os, sys
ppid = os.getppid()
try:
    with open(f"/proc/{ppid}/environ", "rb") as f:
        f.read(32)
    sys.stderr.write("ENVIRON_READABLE")
    sys.exit(2)
except PermissionError:
    print("PROC_BLOCKED")
    sys.exit(0)
PY);

    try {
        $stdout = (new BoundedToolProcess)->run(
            command: ['python3', $probe],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10.0,
        );

        expect(trim($stdout))->toBe('PROC_BLOCKED');
    } finally {
        @unlink($probe);
        @rmdir($dir);
    }
});
