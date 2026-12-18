<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Pipeline\ChunkStitcher;
use App\Services\Procurement\Extraction\Pipeline\ExtractionSemanticValidator;
use App\Services\Procurement\Extraction\Pipeline\WindowExtractionTask;
use App\Services\Procurement\Extraction\Pipeline\WindowPlanner;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use App\Services\Procurement\Extraction\Publication\EstimatePublisher;
use App\Services\Procurement\Prepare\Tools\PositionManifestBuilder;
use App\Services\Procurement\Screening\ScreeningContract;
use App\Services\Procurement\Screening\ScreeningPolicy;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Application\Validation\StructuredTaskValidator;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AgentHubReplay;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

use function Pest\Laravel\call;
use function Pest\Laravel\freezeTime;

function replayAgentHubContext(): PinnedLlmContext
{
    return new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
        'billing_mode' => 'subscription_quota', 'agenthub_supports_job_priority' => true,
    ], ['effort' => 'low']);
}

test('AgentHub от скрининга до проверки партии по независимому PositionManifest', function (): void {
    $stream = fopen(base_path('tests/Fixtures/Llm/AgentHub/source.txt'), 'rb');
    Assert::assertIsResource($stream);
    try {
        $manifest = PositionManifestBuilder::pdf($stream, degraded: false);
    } finally {
        fclose($stream);
    }
    expect($manifest->confidence)->toBe('exact')->and($manifest->entries)->toHaveCount(2);
    $hash = new ContentHash($manifest->representationHash);
    $coverage = '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"pages":[{"page":1,"status":"native_text"}]}';
    $text = AgentHubReplay::read('source.txt');
    $representation = new AnalysisRepresentation;
    $source = $representation->source($text, $hash, $coverage, [
        'position_manifest' => $manifest->fields(), 'candidate_rows' => 5,
    ]);
    $screening = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $tasks = new TaskManifest([
        new TaskSnapshot($screening->purpose, $screening->prompt, $screening->schema),
        new TaskSnapshot(TaskPurpose::Rows, new PromptSnapshot('Извлеки позиции окна', 1), AiFixtures::schema(PageExtractionOutputV2::class)),
    ]);
    $recipe = new AnalysisRecipe(ContentHash::of('prepare/1'), AnalysisRecipe::POSITION_ANALYZER, $tasks,
        replayAgentHubContext(), new CoverageStrategy(8, 1), 'RUB', 'ru-RU');
    $run = new AnalysisRunSnapshot(ProcessUuid::derived('agenthub-replay'), 1, 1, $hash, $recipe, 1, 1, 1, 'replay', source: $source);

    $validator = new StructuredTaskValidator;
    $raw = AgentHubReplay::completed('screening', AgentHubFixtures::JOB);
    $classified = $validator->validate($screening, $raw, 'STOP');
    Assert::assertInstanceOf(ScreeningOutputV2::class, $classified->data);
    expect($classified->disposition)->toBe(StructuredDisposition::Accepted)
        ->and((new ScreeningPolicy)->decide($classified->data, $recipe->screening)->disposition)->toBe(ScreeningDisposition::Extract);

    $range = new PositionRange(0, count($manifest->entries));
    $plan = (new WindowPlanner)->plan($run, 1, $range, []);
    $window = $plan->windows[0];
    $task = WindowExtractionTask::for($window, $range);
    $slice = $representation->positionSlice($text, $coverage, $source, $range);
    $operation = new ProviderOperationPlan(
        new RequestIdentity($recipe->hash->hex, $window->inputHash->hex, OperationPurpose::Generate, 0, $run->id->value, taskPurpose: 'rows'),
        $recipe->llm, FinancialFixtures::zeroPricing(), 'fixture',
        generation: new ProviderGenerationInput($task->prompt, $slice, (new ProviderSchemaCompiler)->compile($task->schema)),
    );
    $codec = new AgentHubWireCodec;
    $wire = $codec->compileGeneration($operation, AgentHubReplay::ORIGIN);
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs' => Http::response(AgentHubReplay::read('extraction.ack.json'), 202)]);
    $response = Http::withBody($wire->body, 'application/json')->send($wire->method, $wire->endpoint);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['priority'] === 100 && $request['attachments'] === [] && $request['allow_paid_fallback'] === false);
    $ack = AsyncOperationAck::fromMetadata(CanonicalJson::decodeAssocObject($response->body()));
    expect($response->status())->toBe(202)->and($ack->status)->toBe(AsyncOperationStatus::Queued);
    $extraction = AgentHubReplay::completed('extraction', $ack->jobId, $codec->requestHash($wire, []));
    $validated = $validator->validate($task, $extraction, 'STOP');
    expect($validated->errors)->toBe([])
        ->and($validated->disposition)->toBe(StructuredDisposition::Accepted);
    Assert::assertInstanceOf(PageExtractionOutputV2::class, $validated->data);

    $output = $validated->data;
    $batch = ExtractionSemanticValidator::positions($manifest, $range, $output->rows);
    $ref = new ArtifactRef('local', 'replay/rows', ContentHash::of(CanonicalJson::encode($output->toArray())));
    [$checkpoint, $chunks] = $batch->project($window, new ExtractionCheckpoint([$range], []), $output, $ref);
    expect($checkpoint->pending)->toBe([])->and($chunks)->toHaveCount(1);

    DB::shouldReceive('selectOne')->once()->andReturn((object) [
        'screening_result' => $raw, 'analysis_track' => $classified->data->recommended_track?->value,
    ]);
    $stitched = (new ChunkStitcher)->stitch($plan, $chunks);
    $document = CanonicalEstimateDocument::fromStitched($stitched, null, null);
    EstimatePublisher::assertComplete([$document], $manifest);
    expect($document->positionAnchors)->toBe(['page:0:line:1', 'page:0:line:3'])
        ->and($document->header['rows_expected'])->toBe(2)
        ->and($document->header['rows_extracted'])->toBe(2)
        ->and($document->header['total_amount'])->toBe('900.00')
        ->and($document->header['validation_status'])->toBe('valid')
        ->and($document->header['passport'])->toContain('lsr_bim');
});

test('AgentHub отклоняет обрезанный JSON модели даже при подтверждённом хеше', function (): void {
    $raw = AgentHubReplay::completed('truncated', '99999999-8888-4777-8666-555555555553');
    $task = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $result = (new StructuredTaskValidator)->validate($task, $raw, 'STOP');
    expect($result->disposition)->toBe(StructuredDisposition::InvalidSchema)
        ->and($result->errors)->toContain('invalid_json')
        ->and($result->data)->toBeNull();
});

test('обрыв HTTP 200 при чтении квитанции AgentHub оставляет исход неизвестным', function (): void {
    $job = AgentHubFixtures::JOB;
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs/'.$job.'/receipt' => Http::response(AgentHubReplay::read('invalid.receipt.txt'))]);
    $receipt = (new AgeltoAgentHubClient)->getReceipt(AgentHubReplay::exchange(...), $job);
    $assessment = (new AgentHubReceiptPolicy)->assess(OperationPurpose::Generate, $receipt->status(), AgentHubReplay::envelope($receipt, null));

    expect($assessment->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($assessment->cost)->toBeNull()
        ->and($assessment->retryAfterSeconds)->toBeNull();
    Http::assertSentCount(1);
});

test('AgentHub отклоняет результат при несовпадении SHA-256 с квитанцией', function (): void {
    $job = AgentHubFixtures::JOB;
    $receipt = AgentHubReplay::receipt('screening', $job);
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs/'.$job.'/result' => Http::response(
        str_replace('0.95', '0.15', AgentHubReplay::read('screening.result.json')),
    )]);
    $result = (new AgeltoAgentHubClient)->getResult(AgentHubReplay::exchange(...), $job);
    $hash = $receipt->json('result_sha256');
    Assert::assertIsString($hash);
    expect((new AgentHubWireCodec)->verifiedResult($result->body(), $job, $hash))->toBeNull();
});

test('AgentHub 413 upload_limit останавливает отправку после multipart', function (): void {
    $url = AgentHubReplay::ORIGIN.'/v1/files';
    Http::fake([$url => Http::response(AgentHubReplay::read('upload_limit.json'), 413)]);
    expect(fn () => (new AgeltoAgentHubClient)->uploadFile(AgentHubReplay::exchange(...), 'source.txt', AgentHubReplay::read('source.txt')))
        ->toThrow(OperationDenied::class, 'agenthub_upload_input_rejected');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === $url && str_contains($request->body(), 'filename="source.txt"'));
});

test('AgentHub pool_busy сохраняет Retry-After и откладывает отправку до освобождения слота', function (): void {
    $task = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: 'screening'),
        replayAgentHubContext(), FinancialFixtures::zeroPricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, AgentHubReplay::ORIGIN, 'Скрининг', 'Смета', $task->schema->object());
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs' => Http::response(AgentHubReplay::read('pool_busy.json'), 429, ['Retry-After' => '17'])]);
    $response = Http::withBody($wire->body, 'application/json')->send($wire->method, $wire->endpoint);
    $assessment = (new AgentHubReceiptPolicy)->assessWithHeaders(OperationPurpose::Generate, $response->status(), $response->body(), ['Retry-After' => $response->header('Retry-After')]);
    $code = AgentHubReceiptPolicy::extractHubErrorCode($response->body());

    expect($assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($assessment->retryAfterSeconds)->toBe(17)
        ->and(AgentHubReceiptPolicy::transientCapacityDeferralCode($code))->toBe('capacity_wait');
});

test('AgentHub распознаёт временный отказ по последней попытке терминальной квитанции', function (string $code, string $job, int $status): void {
    $receipt = AgentHubReplay::receipt($code, $job);
    $body = AgentHubReplay::envelope($receipt, null);
    $assessment = (new AgentHubReceiptPolicy(static fn (): bool => false))->assess(OperationPurpose::Generate, $receipt->status(), $body);
    $probe = AgentHubAsyncGeneration::resolveFailureProbeEnvelope($receipt->status(), $body);

    Assert::assertNotNull($probe);
    expect($assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($probe['hub_error_code'])->toBe($code)
        ->and($probe['http_status'])->toBe($status)
        ->and(AgentHubReceiptPolicy::transientCapacityDeferralCode($code))->toBeNull();
    Http::assertSentCount(1);
})->with([
    ['provider_error', '99999999-8888-4777-8666-555555555554', 503],
    ['timeout', '99999999-8888-4777-8666-555555555556', 504],
]);

test('подпись webhook AgentHub привязана к исходным байтам события', function (): void {
    $secret = 'replay-only';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);
    freezeTime();
    $timestamp = now()->timestamp;
    $body = AgentHubReplay::read('webhook.json');
    $running = str_replace('COMPLETED', 'RUNNING', $body);
    $signature = hash_hmac('sha256', $timestamp.'.'.$running, $secret);
    $headers = ['HTTP_X_AGENTHUB_SIGNATURE_256' => "t={$timestamp},v1={$signature}", 'CONTENT_TYPE' => 'application/json'];

    call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $running)
        ->assertOk()->assertExactJson(['ignored' => true]);
    call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $body)
        ->assertUnauthorized()->assertJson(['error' => 'Invalid webhook signature.']);
    Http::assertNothingSent();
});
