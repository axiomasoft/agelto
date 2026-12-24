<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore\Http;

use App\Dto\Procurement\Network\Control\OutboundExecutionContext;
use App\Dto\Procurement\Network\Control\OutboundOperationHandle;
use App\Dto\Procurement\Network\Control\OutboundRequestPlan;
use App\Dto\Procurement\Network\Http\SafeUrl;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\RequestProfile;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Network\IdempotencyClass;
use App\Enums\Procurement\Network\OutboundOperationKind;
use App\Enums\Procurement\Network\TrafficClass;
use App\Models\Procurement\Proxyma\TargetLink;
use App\Repositories\Procurement\Network\OutboundOperationRepository;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use Illuminate\Support\Facades\DB;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\Postgres\FixtureTables;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\NetworkFixtures;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;
use Tests\Support\TestEnvironmentGuard;

/** Real owners, catalog and PostgreSQL. Only health readiness/time facts are fixture setup. */
final class PermitFixtures
{
    private ?WireFixture $wireFixture;

    public readonly string $code;

    public readonly ProcessUuid $target;

    public readonly ProcessUuid $routeId;

    public readonly RequestProfile $profile;

    public readonly SafeUrl $url;

    public function __construct(?WireFixture $wire = null, bool $tls = false)
    {
        $this->wireFixture = $wire;
        $this->code = 'permit_'.bin2hex(random_bytes(6));
        NetworkFixtures::platform($this->code);
        $this->url = $wire?->url('/ok', $tls) ?? new SafeUrl('https://example.test/ok');
        $this->profile = TransportFixtures::profile(['total_seconds' => 4]);
        app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions($this->code, [
            new SourceTargetDefinition('card', 'detail', $this->url->origin, [$this->profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $this->target = new ProcessUuid(DB::table('prc_source_targets')->where('target_key', 'card')->whereNull('retired_at')
            ->where('platform_id', DB::table('prc_platforms')->where('code', $this->code)->value('id'))->sole()->id);
        $this->routeId = new ProcessUuid(ProxymaCallerFixtures::DIRECT_ROUTE_ID);
    }

    public static function clean(): void
    {
        TestEnvironmentGuard::assertActiveTestDatabase(app());
        if (getenv('PROCESS_CORE_TEST') !== '1') {
            throw new \LogicException('Permit fixtures require isolated core rig.');
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        DB::table('prc_observation_applications')->whereIn('observation_id', DB::table('prc_observations')->select('observation_id')->whereIn('kind', ['adapter_validation', 'adapter_validation_reset']))->delete();
        DB::table('prc_observations')->whereIn('kind', ['adapter_validation', 'adapter_validation_reset'])->delete();
        FixtureTables::truncateCascade(['prc_adapter_health', 'prc_source_targets', 'prc_outbound_operations', 'prc_proxyma_target_links']);
        if (DB::getSchemaBuilder()->hasTable('pxm_attempts')) {
            FixtureTables::truncateCascade(['pxm_attempts']);
        }
        DB::table('prc_control_scopes')->whereIn('scope_key', ['system', 'monitoring'])->update(['desired_mode' => 'enabled']);
    }

    public function context(?\Closure $checkpoint = null, OutboundOperationKind $kind = OutboundOperationKind::Standalone, ?ProcessUuid $probeToken = null): OutboundExecutionContext
    {
        $owner = app(ProcessTransaction::class)->run(fn () => app(OutboundOperationRepository::class)->open(
            LedgerFixtures::uuid(), LedgerFixtures::uuid(), $kind, null, 'fixture.permits', LedgerFixtures::hash('policy'),
            ['acquisition:platform:'.$this->code], 120, 120, $probeToken,
        ));

        return new OutboundExecutionContext($owner, fn ($handle) => app(ProcessTransaction::class)->run(fn () => app(OutboundOperationRepository::class)->renew($handle, 120)), $checkpoint, 120, 15);
    }

    public static function importContext(string $operationId): OutboundExecutionContext
    {
        $row = DB::table('prc_outbound_operations')->where('id', $operationId)->sole();
        $lease = new OutboundOperationHandle(new ProcessUuid($row->id), OutboundOperationKind::from($row->kind),
            (int) $row->generation, new ProcessUuid($row->owner_token),
            new \DateTimeImmutable($row->lease_until), new \DateTimeImmutable($row->deadline_at));

        return new OutboundExecutionContext($lease, static fn () => $lease, static function (): void {}, 60, 15);
    }

    public function gate(): CallerGate
    {
        if (! DB::table((new TargetLink)->getTable())->where('source_target_id', $this->target->value)->exists()
            || ! DB::table(PackageSchema::tables()['routes'])->where('id', ProxymaCallerFixtures::DIRECT_ROUTE_ID)->exists()) {
            ProxymaCallerFixtures::install($this->wireFixture ?? throw new \LogicException('Wire fixture required for execution.'));
        }

        return ProxymaCallerFixtures::gate($this->routeId->value);
    }

    public function plan(TrafficClass $class = TrafficClass::Detail, ?SafeUrl $url = null, ?ProcessUuid $physicalId = null): OutboundRequestPlan
    {
        return new OutboundRequestPlan($physicalId ?? LedgerFixtures::uuid(), $this->target, 'GET', $url ?? $this->url, $this->profile, $class, IdempotencyClass::ReadOnly);
    }
}
