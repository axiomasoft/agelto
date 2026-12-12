<?php

declare(strict_types=1);

use App\Dto\Platforms\Eis\EisPolicy;
use App\Dto\Procurement\Acquisition\Fetch\FetchItemRejected;
use App\Dto\Procurement\Network\Http\TransferBudget;
use App\Dto\Procurement\Network\Outcome\TransportSucceeded;
use App\Dto\Procurement\Process\Outcomes\StageFailedItem;
use App\Enums\Procurement\Platform\AssessmentReason;
use App\Services\Platforms\Eis\Card\EisCardCatalog;
use App\Services\Platforms\Eis\Card\EisDetailParser;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Platforms\Eis\EisDetailSource;
use App\Services\Procurement\Acquisition\Diagnostics\AcquisitionAssessment;
use App\Services\Procurement\Acquisition\Listing\AcquisitionSources;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionArtifacts;
use App\Services\Procurement\Acquisition\Orchestration\AcquisitionPlatformOutbound;
use App\Services\Procurement\Network\UrlPolicy;
use App\Services\Procurement\Platform\Contracts\DesktopListingTransport;
use App\Services\Procurement\Platform\FetchOutcomeBridge;
use App\Services\Procurement\Proxyma\Caller\CallerGate;
use App\Services\Procurement\Proxyma\Caller\CallerOutbound;
use App\Services\Procurement\Proxyma\Catalog\ProfileBindings;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Platforms\Contract\ContractRuntime;
use Tests\Support\Platforms\Eis\EisContractManifest;
use Tests\Support\ProcessCore\ContractFixtures;

pest()->group('acquisition-operations');

test('при несовпадении номера закупки сохраняется именно полученная через BrowseHub карточка', function (bool $statusOnly): void {
    Storage::fake('s3');
    config()->set([
        'acquisition.raw_disk' => 's3',
        'acquisition.raw_html_retention_enabled' => false,
        'platforms.eis.detail_transport' => 'desktop_browser',
        'platforms.eis.detail_source_mode' => 'html',
    ]);

    $context = ContractRuntime::context();
    $outbound = new AcquisitionPlatformOutbound(
        app(CallerOutbound::class),
        new CallerGate(new ProfileBindings([])),
        new UrlPolicy((new EisDefinition(config()))->definition()->sourceTargets->origins()),
        new TransferBudget(65536, 65536),
        $context,
        $context,
        app(AcquisitionArtifacts::class),
    );
    $assessment = new AcquisitionAssessment($outbound->rejection(...));
    $body = '<html><body><a class="cardMainInfo__purchaseLink">№ 00043</a></body></html>';
    $taskId = ContractFixtures::id(4);
    $desktop = Mockery::mock(DesktopListingTransport::class);
    $desktop->shouldReceive('fetch')->once()->andReturn(new TransportSucceeded(ContractRuntime::response($body, 'text/html'), $taskId));
    $desktop->shouldReceive('reject')->once()->with($taskId, 'detail_parse_rejected_identity_mismatch', Mockery::type('string'));
    $source = new EisDetailSource(
        new EisPolicy(config()),
        (new EisCardCatalog)->routes(),
        app(EisDetailParser::class),
        $outbound,
        ContractFixtures::id(5),
        desktopTransport: $outbound->desktopListingTransport($desktop),
    );
    $request = EisContractManifest::detailRequest();
    $rejected = $statusOnly
        ? AcquisitionSources::status($source, $assessment)->refresh($request, $context)
        : AcquisitionSources::detail($source, $assessment)->fetchPart($request, 'common-info', $context);

    expect($rejected)->toBeInstanceOf(FetchItemRejected::class)
        ->and($rejected->assessment->reason)->toBe(AssessmentReason::IdentityMismatch)
        ->and($context->successfulRequestIds())->toBe([$taskId]);
    $outcome = app(FetchOutcomeBridge::class)->failure($rejected);
    expect($outcome)->toBeInstanceOf(StageFailedItem::class)
        ->and($outcome->evidence->key)->toStartWith('raw/acquisition/'.$taskId->value.'/')
        ->and($outcome->evidence->sha256->hex)->toBe(hash('sha256', $body))
        ->and(Storage::disk($outcome->evidence->disk)->get($outcome->evidence->key))->toBe($body);
})->with(['detail' => false, 'status_refresh' => true]);
