<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\AnalysisRecipe;
use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Extraction\ExtractionCheckpoint;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\CoverageStrategy;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Ai\TaskPurpose;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubDocumentOptions;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubReceiptPolicy;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\ReferenceBundle;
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
use ControLlm\Contracts\Async\AsyncOperationWake;
use ControLlm\Domain\Dto\Async\AsyncOperationAck;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\ReceiptAssessment;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Dto\Requests\TaskManifest;
use ControLlm\Domain\Dto\Requests\TaskSnapshot;
use ControLlm\Domain\Enums\AsyncOperationStatus;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Domain\Enums\ReceiptOutcome;
use ControLlm\Domain\Enums\StructuredDisposition;
use ControLlm\Errors\OperationDenied;
use ControLlm\Infrastructure\Eloquent\ExecutionTarget;
use Illuminate\Database\Connection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Opis\JsonSchema\CompliantValidator;
use PHPUnit\Framework\Assert;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AgentHubReplay;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

use function Pest\Laravel\call;
use function Pest\Laravel\freezeTime;

/** @param array<string,bool|int|string|null> $options */
function replayAgentHubContext(array $options = []): PinnedLlmContext
{
    return new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        ...$options,
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
        'billing_mode' => 'subscription_quota', 'agenthub_supports_job_priority' => true,
    ], ['effort' => 'low']);
}

/** @return array{AnalysisRunSnapshot, string} */
function replayPositionRun(string $text): array
{
    $stream = fopen('php://temp', 'w+b');
    Assert::assertIsResource($stream);
    try {
        fwrite($stream, $text);
        rewind($stream);
        $manifest = PositionManifestBuilder::pdf($stream, degraded: false);
    } finally {
        fclose($stream);
    }
    expect($manifest->confidence)->toBe('exact');
    $hash = new ContentHash($manifest->representationHash);
    $coverage = '{"unit":"page","source_units":1,"covered":[[0,1]],"missing":[],"pages":[{"page":1,"status":"native_text"}]}';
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

    return [$run, $coverage];
}

test('AgentHub от скрининга до проверки партии по независимому PositionManifest', function (): void {
    $text = AgentHubReplay::read('source.txt');
    [$run, $coverage] = replayPositionRun($text);
    $source = $run->source;
    Assert::assertNotNull($source);
    $manifest = $source->positions;
    Assert::assertNotNull($manifest);
    expect($manifest->entries)->toHaveCount(2);
    $recipe = $run->recipe;
    $screening = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $validator = new StructuredTaskValidator;
    [$raw, $finish] = AgentHubReplay::completedWithReason('screening', AgentHubFixtures::JOB);
    $classified = $validator->validate($screening, $raw, $finish);
    Assert::assertInstanceOf(ScreeningOutputV2::class, $classified->data);
    expect($classified->disposition)->toBe(StructuredDisposition::Accepted)
        ->and((new ScreeningPolicy)->decide($classified->data, $recipe->screening)->disposition)->toBe(ScreeningDisposition::Extract);

    $range = new PositionRange(0, count($manifest->entries));
    $plan = (new WindowPlanner)->plan($run, 1, $range, []);
    $window = $plan->windows[0];
    $task = WindowExtractionTask::for($window, $range);
    $slice = (new AnalysisRepresentation)->positionSlice($text, $coverage, $source, $range);
    $operation = new ProviderOperationPlan(
        new RequestIdentity($recipe->hash->hex, $window->inputHash->hex, OperationPurpose::Generate, 0, $run->id->value, taskPurpose: 'rows'),
        $recipe->llm, FinancialFixtures::zeroPricing(), 'fixture',
        generation: new ProviderGenerationInput($task->prompt, $slice, (new ProviderSchemaCompiler)->compile($task->schema)),
    );
    $codec = new AgentHubWireCodec;
    $wire = $codec->compileGeneration($operation, AgentHubReplay::ORIGIN);
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs' => Http::response(AgentHubReplay::read('extraction.ack.json'), 202)]);
    $response = AgentHubReplay::submit($wire);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request['priority'] === 100 && $request['attachments'] === [] && $request['allow_paid_fallback'] === false);
    Assert::assertNotNull($response->body());
    $ack = AsyncOperationAck::fromMetadata(CanonicalJson::decodeAssocObject($response->body()));
    expect($response->status)->toBe(202)->and($ack->status)->toBe(AsyncOperationStatus::Queued);
    [$extraction, $finish] = AgentHubReplay::completedWithReason('extraction', $ack->jobId, $codec->requestHash($wire, []));
    $validated = $validator->validate($task, $extraction, $finish);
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
    [$raw, $finish] = AgentHubReplay::completedWithReason('truncated', '99999999-8888-4777-8666-555555555553');
    $task = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $result = (new StructuredTaskValidator)->validate($task, $raw, $finish);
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
    $codec = new AgentHubWireCodec;
    expect($codec->verifiedResult($result->body(), $job, $hash))->toBeNull()
        ->and($codec->verifiedResult(AgentHubReplay::read('screening.result.json'), $job, $hash))->not->toBeNull();
    Http::assertSentCount(1);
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

function replaySubmission(string $file, int $status, string $retryAfter): ReceiptAssessment
{
    $task = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: 'screening'),
        replayAgentHubContext(), FinancialFixtures::zeroPricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, AgentHubReplay::ORIGIN, 'Скрининг', 'Смета', $task->schema->object());
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs' => Http::response(AgentHubReplay::read($file), $status, ['Retry-After' => $retryAfter])]);
    $response = AgentHubReplay::submit($wire);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST' && $request->url() === AgentHubReplay::ORIGIN.'/v1/jobs');
    Assert::assertSame($status, $response->status);
    Assert::assertNotNull($response->body());

    return (new AgentHubReceiptPolicy)->assessWithHeaders(OperationPurpose::Generate, $response->status, $response->body(), $response->headers);
}

test('AgentHub откладывает повтор без списания при временном отказе постановки', function (int $status, string $file, string $reason, string $retryAfter, ?int $seconds): void {
    $assessment = replaySubmission($file, $status, $retryAfter);
    $code = AgentHubReceiptPolicy::extractHubErrorCode(AgentHubReplay::read($file));
    expect($assessment->outcome)->toBe(ReceiptOutcome::NonbillableRetry)
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->retryAfterSeconds)->toBe($seconds)
        ->and(AgentHubReceiptPolicy::transientCapacityDeferralCode($code))->toBe($reason);
})->with([
    [429, 'pool_busy.json', 'capacity_wait', '17', 17],
    [429, 'pool_busy.json', 'capacity_wait', '0', 1],
    [503, 'route_unavailable.json', 'provider_unavailable', '23', 23],
    [503, 'route_unavailable.json', 'provider_unavailable', '9999999', 86400],
    [503, 'route_unavailable.json', 'provider_unavailable', 'broken', null],
]);

test('AgentHub не повторяет терминальный отказ даже с Retry-After', function (int $status, string $file): void {
    $assessment = replaySubmission($file, $status, '17');
    expect($assessment->outcome)->toBe(ReceiptOutcome::BilledError)
        ->and($assessment->policyEvidence)->toBe('agenthub/1:submit_rejected')
        ->and($assessment->cost)->toBe('0.00000000')
        ->and($assessment->retryAfterSeconds)->toBeNull();
})->with([
    [401, 'unauthorized.json'],
    [403, 'forbidden.json'],
    [409, 'idempotency_conflict.json'],
    [422, 'validation_failed.json'],
    [400, 'content_policy.json'],
]);

test('AgentHub не считает оборванный отказ доказательством безопасного повтора', function (int $status): void {
    $assessment = replaySubmission('invalid.submit.txt', $status, '17');
    expect($assessment->outcome)->toBe(ReceiptOutcome::Unknown)
        ->and($assessment->cost)->toBeNull()
        ->and($assessment->retryAfterSeconds)->toBeNull();
})->with([409, 429, 503]);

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
    freezeTime();
    $body = AgentHubReplay::read('webhook.json');
    $running = str_replace('COMPLETED', 'RUNNING', $body);
    $headers = replayWebhookHeaders($running, now()->getTimestamp());

    call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $running)
        ->assertOk()->assertExactJson(['ignored' => true]);
    call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $body)
        ->assertUnauthorized()->assertJson(['error' => 'Invalid webhook signature.']);
    Http::assertNothingSent();
});

test('расширение квитанции с LENGTH несовместимо с v1 и не разрешает извлечение', function (): void {
    $job = '99999999-8888-4777-8666-555555555553';
    [$raw] = AgentHubReplay::completedWithReason('truncated', $job);
    $receipt = CanonicalJson::decodeObject(AgentHubReplay::read('truncated.receipt.json'));
    $extension = CanonicalJson::decodeObject(AgentHubReplay::read('truncated.extension.json'));
    Assert::assertIsString($extension->finish_reason);
    $receipt->finish_reason = $extension->finish_reason;
    $schema = CanonicalJson::decodeObject((string) file_get_contents(base_path('tests/Fixtures/Llm/agenthub_terminal_receipt.v1.schema.json')));
    expect((new CompliantValidator)->validate($receipt, $schema)->isValid())->toBeFalse();
    $task = (new ScreeningContract)->task(new PromptSnapshot('Классифицируй документ', 1));
    $result = (new StructuredTaskValidator)->validate($task, $raw, $receipt->finish_reason);
    expect($receipt->finish_reason)->toBe('LENGTH')
        ->and($result->disposition)->toBe(StructuredDisposition::Unsupported)
        ->and($result->data)->toBeNull();
});

test('пропуск в ответе AgentHub оставляет в дозапросе только вторую позицию', function (): void {
    $text = AgentHubReplay::read('source.txt');
    [$run, $coverage] = replayPositionRun($text);
    $source = $run->source;
    Assert::assertNotNull($source);
    $manifest = $source->positions;
    Assert::assertNotNull($manifest);
    $range = new PositionRange(0, 2);
    $window = (new WindowPlanner)->plan($run, 1, $range, [])->windows[0];
    $raw = AgentHubReplay::completed('extraction', '99999999-8888-4777-8666-555555555552');
    $output = PageExtractionOutputV2::from(CanonicalJson::decodeAssocObject($raw));
    $output->rows = [$output->rows[0]];
    $batch = ExtractionSemanticValidator::positions($manifest, $range, $output->rows);
    $ref = new ArtifactRef('local', 'replay/partial', ContentHash::of(CanonicalJson::encode($output->toArray())));
    [$checkpoint, $chunks] = $batch->project($window, new ExtractionCheckpoint([$range], []), $output, $ref);
    expect($chunks)->toHaveCount(1)
        ->and($batch->accepted)->toEqual([new PositionRange(0, 1)])
        ->and($checkpoint->pending)->toEqual([new PositionRange(1, 2)]);
    $missing = $checkpoint->pending[0];
    Assert::assertInstanceOf(PositionRange::class, $missing);
    $slice = (new AnalysisRepresentation)->positionSlice($text, $coverage, $source, $missing);
    expect($slice)->toContain('page:0:line:3', 'Монтаж труб');
    Assert::assertStringNotContainsString('page:0:line:1', $slice);
    Assert::assertStringNotContainsString('Демонтаж труб', $slice);

    $partial = new CanonicalEstimateDocument([], [], [], [], [
        ['row_index' => 1, 'section_position' => null, 'work_type_name' => null, 'columns' => []],
    ], [], [], positionAnchors: [$output->rows[0]->source_anchor], windowed: true);
    expect(fn () => EstimatePublisher::assertComplete([$partial], $manifest))
        ->toThrow(PublicationBlocked::class, 'extraction_incomplete');
});

test('AgentHub отклоняет лишнюю позицию и дубль якоря', function (int $coordinate, string $error): void {
    [$run] = replayPositionRun(AgentHubReplay::read('source.txt'));
    $manifest = $run->source?->positions;
    Assert::assertNotNull($manifest);
    $range = new PositionRange(0, 2);
    $window = (new WindowPlanner)->plan($run, 1, $range, [])->windows[0];
    $raw = AgentHubReplay::completed('extraction', '99999999-8888-4777-8666-555555555552');
    $output = PageExtractionOutputV2::from(CanonicalJson::decodeAssocObject($raw));
    $extra = clone $output->rows[0];
    $extra->row = clone $extra->row;
    $extra->source_anchor = 'page:0:line:'.$coordinate;
    $extra->row->row_index = $coordinate;
    $output->rows[] = $extra;
    $validator = new ExtractionSemanticValidator($range, 1, $window->sourceAnchors, positions: $manifest);
    expect($validator->errors($output))->toContain($error)
        ->and(fn () => ExtractionSemanticValidator::positions($manifest, $range, $output->rows))
        ->toThrow(InvalidArgumentException::class, 'Duplicate or foreign position.');
})->with([[1, 'duplicate_row'], [999, 'invalid_source_anchor']]);

test('41 позиция на одной странице разбивается на непрерывные окна ADR 0011', function (): void {
    $lines = array_map(static fn (int $n): string => "{$n} Монтаж труб 3 м 200,00 600,00", range(1, 41));
    [$run] = replayPositionRun("[page:1]\nЛокальная смета № 02-01\n".implode("\n\n", $lines)."\nИтого 24600,00\n");
    $source = $run->source;
    Assert::assertNotNull($source);
    expect($source->positions?->entries)->toHaveCount(41);
    $range = new PositionRange(0, 41);
    $plan = (new WindowPlanner)->plan($run, 1, $range, []);
    $next = 0;
    foreach ($plan->windows as $window) {
        expect($window->range->start)->toBe($next)
            ->and($window->range->end - $next)->toBeLessThanOrEqual(40);
        $next = $window->range->end;
    }
    expect($next)->toBe(41);
    $anchors = $source->positionAnchors($range);
    expect(fn () => new AnalysisWindowSnapshot(ProcessUuid::derived('oversize'), $run, 'oversize', $range, 1, $anchors))
        ->toThrow(InvalidArgumentException::class);
});

test('AgentHub различает сбой codex и неподтверждённый исход agy', function (string $provider, string $job, ReceiptOutcome $outcome): void {
    $receipt = AgentHubReplay::receipt($provider.'-failure', $job);
    $assessment = (new AgentHubReceiptPolicy(static fn (): bool => false))->assess(
        OperationPurpose::Generate, $receipt->status(), AgentHubReplay::envelope($receipt, null),
    );
    expect($receipt->json('provider'))->toBe($provider)
        ->and($assessment->outcome)->toBe($outcome)
        ->and($assessment->cost)->toBe($outcome === ReceiptOutcome::Unknown ? null : '0.00000000')
        ->and($assessment->finishReason)->toBeNull();
    Http::assertSentCount(1);
})->with([
    ['codex', '99999999-8888-4777-8666-555555555557', ReceiptOutcome::NonbillableRetry],
    ['agy', '99999999-8888-4777-8666-555555555558', ReceiptOutcome::Unknown],
]);

test('AgentHub после потери подтверждения ищет то же задание и опрашивает его без повторной постановки', function (): void {
    $key = '00000000-0000-4000-8000-000000000001';
    $job = AgentHubFixtures::JOB;
    $lookup = AgentHubReplay::ORIGIN.'/v1/jobs/by-idempotency/'.$key;
    $path = AgentHubReplay::ORIGIN.'/v1/jobs/'.$job;
    Http::fake([
        $lookup => Http::sequence()->pushStatus(404)->push(['job_id' => $job, 'status' => 'QUEUED']),
        $path => Http::sequence()->pushStatus(503, ['Retry-After' => '5'])
            ->push(['job_id' => $job, 'status' => 'RUNNING'])
            ->push(['job_id' => $job, 'status' => 'COMPLETED']),
    ]);
    $client = new AgeltoAgentHubClient;
    expect($client->lookupByIdempotencyKey(AgentHubReplay::exchange(...), $key)->status())->toBe(404);
    $registered = $client->lookupByIdempotencyKey(AgentHubReplay::exchange(...), $key);
    $ack = AsyncOperationAck::fromMetadata(CanonicalJson::decodeAssocObject($registered->body()));
    expect($ack->status)->toBe(AsyncOperationStatus::Queued)->and($ack->jobId)->toBe($job);
    $unavailable = $client->getJob(AgentHubReplay::exchange(...), $ack->jobId);
    expect($unavailable->status())->toBe(503)->and($unavailable->header('Retry-After'))->toBe('5');
    foreach ([AsyncOperationStatus::Running, AsyncOperationStatus::Completed] as $expected) {
        $response = $client->getJob(AgentHubReplay::exchange(...), $ack->jobId);
        $poll = AsyncOperationAck::fromMetadata(CanonicalJson::decodeAssocObject($response->body()));
        expect($poll->jobId)->toBe($ack->jobId)
            ->and($poll->status)->toBe($expected)
            ->and($poll->status->isTerminal())->toBe($expected === AsyncOperationStatus::Completed);
    }
    Http::assertSentCount(5);
    Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
});

test('AgentHub отклоняет внутреннее состояние или повреждённый идентификатор при опросе', function (string $id, string $status): void {
    $job = AgentHubFixtures::JOB;
    Http::fake([AgentHubReplay::ORIGIN.'/v1/jobs/'.$job => Http::response(['job_id' => $id, 'status' => $status])]);
    $response = (new AgeltoAgentHubClient)->getJob(AgentHubReplay::exchange(...), $job);
    expect(fn () => AsyncOperationAck::fromMetadata(CanonicalJson::decodeAssocObject($response->body())))
        ->toThrow(InvalidArgumentException::class, 'Invalid async operation metadata.');
    Http::assertSentCount(1);
})->with([['broken', 'COMPLETED'], [AgentHubFixtures::JOB, 'SUBMITTING'], [AgentHubFixtures::JOB, 'NEW_STATUS']]);

/** @return array<string,string> */
function replayWebhookHeaders(string $body, int $timestamp): array
{
    $secret = 'replay-only';
    config(['llm.credentials.agenthub_webhook_secret' => $secret]);
    $signature = hash_hmac('sha256', $timestamp.'.'.$body, $secret);

    return ['HTTP_X_AGENTHUB_SIGNATURE_256' => "t={$timestamp},v1={$signature}", 'CONTENT_TYPE' => 'application/json'];
}

test('AgentHub проверяет время подписи и формат webhook до обработки задания', function (int $offset, string $replacement, int $status): void {
    freezeTime();
    $body = str_replace('COMPLETED', $replacement, AgentHubReplay::read('webhook.json'));
    $headers = replayWebhookHeaders($body, now()->getTimestamp() + $offset);
    call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $body)
        ->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
    Http::assertNothingSent();
})->with([
    [-301, 'COMPLETED', 401], [301, 'COMPLETED', 401],
    [-300, 'RUNNING', 200], [300, 'RUNNING', 200],
    [0, 'SUBMITTING', 422], [0, 'UNKNOWN', 422], [0, 'broken"json', 422],
]);

test('AgentHub не будит работу для неизвестного job_id и повторного event_id', function (): void {
    freezeTime();
    $body = AgentHubReplay::read('webhook.json');
    $headers = replayWebhookHeaders($body, now()->getTimestamp());
    $event = CanonicalJson::decodeAssocObject($body)['event_id'];
    $physical = '00000000-0000-4000-8000-000000000001';
    $wake = Mockery::mock(AsyncOperationWake::class);
    $wake->shouldReceive('wakeForPhysicalCall')->once()->with($physical)->andReturnTrue();
    app()->instance(AsyncOperationWake::class, $wake);
    $db = Mockery::mock(Connection::class);
    DB::shouldReceive('getDefaultConnection')->andReturn('pgsql');
    DB::shouldReceive('connection')->andReturn($db);
    DB::shouldReceive('transaction')->times(3)->andReturnUsing(static fn (Closure $operation, int $attempts) => $operation());
    DB::shouldReceive('statement')->with(Mockery::pattern('/^SET LOCAL /'))->andReturnTrue();
    $db->shouldReceive('transactionLevel')->andReturn(0);
    $row = (object) ['physical_call_id' => $physical, 'remote_status' => 'running',
        'last_webhook_event_id' => null, 'webhook_event_ids' => '[]'];
    $duplicate = (object) ['physical_call_id' => $physical, 'remote_status' => 'completed',
        'last_webhook_event_id' => $event, 'webhook_event_ids' => json_encode([$event], JSON_THROW_ON_ERROR)];
    $db->shouldReceive('selectOne')->times(3)->with(Mockery::type('string'), ['default', AgentHubFixtures::JOB])
        ->andReturn(null, $row, $duplicate);
    $db->shouldReceive('selectOne')->once()->with(Mockery::type('string'), ['default'])->andReturnNull();
    $db->shouldReceive('update')->once()->withArgs(static fn (string $sql, array $bindings): bool => $bindings === ['completed', $event, json_encode([$event], JSON_THROW_ON_ERROR), $physical])->andReturn(1);

    foreach ([['ignored' => true], ['ok' => true, 'work_woken' => true], ['duplicate' => true]] as $expected) {
        call('POST', '/api/agenthub/v1/webhook', [], [], [], $headers, $body)->assertOk()->assertExactJson($expected);
    }
    Http::assertNothingSent();
});

test('AgentHub прикрепляет загруженный reference к исходному документу диалогового задания', function (): void {
    config(['llm.agenthub.attach_reference_bundle' => true, 'llm.agenthub.connections.default.estimate_validator_preset' => null]);
    $options = AgentHubDocumentOptions::pin(new ExecutionTarget, 'default', 'structured-document-extractor');
    expect($options['attach_reference_bundle'])->toBeTrue();
    $reference = ReferenceBundle::assemble(null, AgentHubReplay::read('source.txt'), 52428800)->content;
    Assert::assertNotNull($reference);
    $id = 'aaaaaaaa-bbbb-4ccc-8ddd-ffffffffffff';
    $files = AgentHubReplay::ORIGIN.'/v1/files';
    $jobs = AgentHubReplay::ORIGIN.'/v1/jobs';
    Http::fake([
        $files => Http::response(['id' => $id, 'filename' => 'agelto_reference.txt', 'bytes' => strlen($reference), 'sha256' => hash('sha256', $reference)], 201),
        $jobs => Http::response(AgentHubReplay::read('extraction.ack.json'), 202),
    ]);
    $uploaded = (new AgeltoAgentHubClient)->uploadFile(AgentHubReplay::exchange(...), 'agelto_reference.txt', $reference);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: 'attached_full'),
        replayAgentHubContext($options), FinancialFixtures::zeroPricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, AgentHubReplay::ORIGIN, 'Извлеки смету', 'Документ',
        AiFixtures::schema(PageExtractionOutputV2::class)->object(), AgentHubFixtures::FILE, [['file_id' => $uploaded, 'role' => 'reference']]);
    expect(AgentHubReplay::submit($wire)->status)->toBe(202);
    Http::assertSentInOrder([
        fn (Request $request): bool => $request->url() === $files && str_contains($request->body(), 'filename="agelto_reference.txt"')
            && str_contains($request->body(), $reference),
        fn (Request $request): bool => $request->url() === $jobs && $request->method() === 'POST'
            && $request['attachments'] === [
                ['file_id' => AgentHubFixtures::FILE, 'role' => 'document'],
                ['file_id' => $id, 'role' => 'reference'],
            ],
    ]);
    Http::assertSentCount(2);
});

test('таймаут при чтении квитанции AgentHub не запускает повторный POST', function (): void {
    $job = AgentHubFixtures::JOB;
    $path = AgentHubReplay::ORIGIN.'/v1/jobs/'.$job.'/receipt';
    Http::fake([$path => Http::sequence()->pushFailedConnection('Operation timed out')
        ->push(AgentHubReplay::read('screening.receipt.json'))]);
    $client = new AgeltoAgentHubClient;
    expect(fn () => $client->getReceipt(AgentHubReplay::exchange(...), $job))
        ->toThrow(ConnectionException::class, 'Operation timed out');
    $receipt = $client->getReceipt(AgentHubReplay::exchange(...), $job);
    expect($receipt->json('job_id'))->toBe($job)
        ->and($receipt->json('status'))->toBe('COMPLETED');
    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'POST');
});
