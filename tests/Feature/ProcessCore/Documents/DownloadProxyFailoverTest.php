<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Enums\Procurement\Process\Core\WorkState;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use Illuminate\Support\Facades\DB;
use Proxyma\Infrastructure\Database\PackageSchema;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\DownloadFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\Http\PermitFixtures;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\PackageNetworkFacts;
use Tests\Support\ProcessCore\ProxymaCallerFixtures;

pest()->group('transport-and-work-budget', 'document-processing', 'proxy-failover');

beforeEach(function (): void {
    PermitFixtures::clean();
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    $this->wire = new WireFixture;
});

afterEach(function (): void {
    $this->wire->stop();
    PermitFixtures::clean();
});

test('download переключает недоступный proxy на разрешённый, а одиночный proxy не получает direct fallback', function (bool $alternate): void {
    $this->wire->respond('/document', "%PDF-1.4\n1 0 obj <</Type /Catalog>> endobj\n%%EOF\n");
    $f = new DownloadFixtures($this->wire, tls: true);
    config()->set('proxyma.private_proxies', ['127.0.0.1' => ['127.0.0.1']]);
    ProxymaCallerFixtures::install($this->wire, routeStrategy: 'least_recent_authorized');
    $first = ProxymaCallerFixtures::addProxy('127.0.0.1', 1);
    $routes = [$first];
    if ($alternate) {
        $second = ProxymaCallerFixtures::addProxy('127.0.0.1', $this->wire->ports['proxy']);
        if (strcmp($first, $second) > 0) {
            $tables = PackageSchema::tables();
            $firstEndpoint = DB::table($tables['routes'])->where('id', $first)->soleValue('endpoint_id');
            $secondEndpoint = DB::table($tables['routes'])->where('id', $second)->soleValue('endpoint_id');
            DB::table($tables['endpoints'])->where('id', $firstEndpoint)->update(['port' => $this->wire->ports['proxy']]);
            DB::table($tables['endpoints'])->where('id', $secondEndpoint)->update(['port' => 1]);
            $bad = $second;
        } else {
            $bad = $first;
        }
        $routes[] = $second;
    } else {
        $bad = $first;
    }
    ProxymaCallerFixtures::upsertProfile(
        config()->string('outbound.routing.default_profile'),
        $routes,
        strategy: 'least_recent_authorized',
        profileId: ProxymaCallerFixtures::DEFAULT_PROFILE_ID,
    );
    [$input, $work, $context] = $f->running();
    $outcome = $f->handler()->execute($input, $context);
    expect($outcome)->toBeInstanceOf($alternate ? StageSucceeded::class : StageDeferred::class);
    expect(app(WorkFinalizer::class)->finish($context->lease(), $outcome)->state)->toBe($alternate ? WorkState::Succeeded : WorkState::Deferred);
    $attempts = PackageNetworkFacts::attempts()->orderBy('started_at')->get();
    expect($attempts)->toHaveCount($alternate ? 2 : 3)
        ->and($attempts->first()->route_id)->toBe($bad)
        ->and($attempts->pluck('route_id')->unique()->count())->toBe($alternate ? 2 : 1)
        ->and(DB::table('prc_process_work')->where('id', $work->value->value)->value('item_failures'))->toBe(0)
        ->and(DB::table('prc_document_versions')->count())->toBe($alternate ? 1 : 0)
        ->and(array_values(array_filter($this->wire->receipts(), static fn (array $receipt): bool => $receipt['kind'] === 'http')))
        ->toHaveCount($alternate ? 1 : 0);
})->with(['разрешённый proxy' => true, 'одиночный недоступный proxy' => false]);
