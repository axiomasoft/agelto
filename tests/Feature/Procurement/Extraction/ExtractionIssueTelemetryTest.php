<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Process\Inputs\ExtractionWindowInput;
use App\Dto\Procurement\Process\Inputs\PublicationInput;
use App\Repositories\Procurement\Ai\AnalysisRepository;
use App\Services\Procurement\Estimate\EstimatePipelineTelemetryService;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Process\Infrastructure\ProcessTransaction;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use Illuminate\Support\Facades\DB;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\TransportFailure;
use Proxyma\Domain\Execution\TransportMetrics;
use Tests\Support\ProcessCore\Http\WireFixture;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;
use Tests\Support\ProcessCore\ProviderSendFixtures;

test('оператор видит последнюю остановку текущего неопубликованного разбора и число завершённых окон', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared();
    $analysis = app(AnalysisRepository::class);
    $transactions = app(ProcessTransaction::class);
    $transactions->run(fn () => $analysis->storeRunLocked($run));
    $record = DB::table('prc_analysis_runs')->where('id', $run->id->value);
    $record->update(['complexity_tier' => 'high']);
    $issues = static fn () => collect(app(EstimatePipelineTelemetryService::class)->snapshot()['extraction_issues'])
        ->where('run_id', $run->id->value)->values();

    $publication = $transactions->run(fn () => LedgerFixtures::storeWork(new PublicationInput($run->id, $run->recipe->hash, $run->generation)));
    $publicationWork = DB::table('prc_process_work')->where('id', $publication->value->value);
    expect($issues())->toHaveCount(0);
    $publicationWork->update(['state' => 'failed_item', 'reason_code' => 'contract_rejected', 'updated_at' => now()->subMinute()]);
    expect($issues()->sole())->toMatchArray([
        'stage' => 'publication', 'reason_code' => 'contract_rejected', 'document_id' => $documentId,
        'windows_complete' => 0, 'windows_total' => 0, 'publication_status' => 'unpublished',
    ]);

    $plan = (new WindowPlanner)->plan($run, 1, new PageRange(0, 4), $run->source->anchors);
    $extraction = $transactions->run(function () use ($analysis, $run, $plan) {
        foreach ($plan->windows as $window) {
            $analysis->storeWindowLocked($window);
        }

        return LedgerFixtures::storeWork(new ExtractionWindowInput($run->id, $plan->windows[1]->windowKey, $run->recipe->hash));
    });
    DB::table('prc_analysis_windows')->where('id', $plan->windows[0]->id->value)->update(['state' => 'complete']);
    DB::table('prc_analysis_windows')->where('id', $plan->windows[1]->id->value)->update(['state' => 'partial']);
    DB::table('prc_process_work')->where('id', $extraction->value->value)->update([
        'state' => 'blocked', 'reason_code' => 'provider_result_unknown', 'provider_recovery_due_at' => now()->addMinute(),
        'updated_at' => now(),
    ]);
    expect($issues()->sole())->toMatchArray([
        'run_id' => $run->id->value, 'document_id' => $documentId, 'stage' => 'extraction',
        'reason_code' => 'provider_result_unknown', 'complexity_tier' => 'high', 'source_pages' => 4,
        'windows_complete' => 1, 'windows_total' => 2, 'publication_status' => 'unpublished', 'timeout_phase' => null,
    ]);

    $document = DB::table('prc_documents')->where('id', $documentId);
    $document->update(['removed_at' => now()]);
    expect($issues())->toHaveCount(0);
    $document->update(['removed_at' => null]);
    $version = DB::table('prc_document_versions')->where('id', $run->documentVersionId);
    $version->update(['current_analysis_run_id' => null]);
    expect($issues())->toHaveCount(0);
    $version->update(['current_analysis_run_id' => $run->id->value]);
    $record->update(['publication_status' => 'published', 'publication_digest' => DB::raw("decode(repeat('00',32),'hex')")]);
    expect($issues())->toHaveCount(0);
})->group('analysis-execution');

test('таймаут физического вызова не приписывается другой остановленной работе того же анализа', function (): void {
    $server = new WireFixture;
    try {
        $fixture = new ProviderSendFixtures($server);
        $gate = $fixture->gate();
        $callId = $fixture->operation->physicalCallId;
        expect($gate->claimSend($fixture->operation, $fixture->wire)->transport)->not->toBeNull();
        $requests = app(RequestRepository::class);
        DB::transaction(fn () => $requests->interruptLocked($requests->get($callId)));
        $gate->recordTransportOutcome($callId, new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Timeout,
            transportAttachment: AttemptResult::failed(TransportFailure::Timeout, curlErrorCode: 28,
                metrics: new TransportMetrics(connectMs: 8, tlsHandshakeMs: 63, totalMs: 120000))));
        $observation = DB::table('pxm_observations as o')->join('pxm_attempts as a', 'a.id', '=', 'o.attempt_id')
            ->where('a.physical_attempt_id', $callId)->where('o.classification', 'transport_failure');
        expect($observation->value('o.evidence->result->failure'))->toBe('timeout')
            ->and($requests->get($callId)->outcome)->toBe('unknown');

        $run = app(AnalysisRepository::class)->getRun($fixture->run);
        $other = app(ProcessTransaction::class)->run(fn () => LedgerFixtures::storeWork(new PublicationInput(
            $run->id, $run->recipe->hash, $run->generation)));
        DB::table('prc_process_work')->where('id', $other->value->value)->update([
            'state' => 'blocked', 'reason_code' => 'provider_result_unknown', 'provider_recovery_due_at' => now()->addMinute(),
        ]);
        $row = collect(app(EstimatePipelineTelemetryService::class)->snapshot()['extraction_issues'])->sole('run_id', $run->id->value);
        expect($row['work_id'])->toBe($other->value->value)
            ->and($row['timeout_phase'])->toBeNull()
            ->and($server->receipts())->toBe([]);
    } finally {
        $server->stop();
    }
})->group('analysis-execution');
