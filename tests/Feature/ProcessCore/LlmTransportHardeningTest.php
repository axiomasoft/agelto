<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgeltoAgentHubClient;
use App\Services\Procurement\Extraction\Pipeline\UntrustedDocumentSanitizer;
use App\Services\Procurement\Extraction\Provider\AgentHubAsyncGeneration;
use ControLlm\Application\Execution\ProviderTransportOutcome;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Domain\Enums\ProviderTransportFailure;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\ReceiptUnavailable;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Proxyma\Domain\Execution\AttemptResult;
use Proxyma\Domain\Execution\HttpResponseHead;
use Proxyma\Domain\Execution\TransportFailure;
use Tests\Support\ProcessCore\FinancialFixtures;

test('ProviderTransportOutcome::isPreSendFailure классифицирует pre-send ошибки и fail-closed для пограничных случаев', function (): void {
    $callId = (string) Str::uuid();

    // True pre-send failures (no status, no wire bytes sent, no partial response head)
    expect((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Deadline))->isPreSendFailure())->toBeTrue()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::ProxyConnect))->isPreSendFailure())->toBeTrue()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Tls))->isPreSendFailure())->toBeTrue()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Connection, curlCode: CURLE_COULDNT_CONNECT))->isPreSendFailure())->toBeTrue()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Connection, curlCode: CURLE_COULDNT_RESOLVE_HOST))->isPreSendFailure())->toBeTrue()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Connection, curlCode: CURLE_SSL_CONNECT_ERROR))->isPreSendFailure())->toBeTrue();

    // Fail-closed cases (timeout, truncated, interrupted, curlCode=0, wireBytes>0, status!=null, partial head)
    expect((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Timeout))->isPreSendFailure())->toBeFalse()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Truncated))->isPreSendFailure())->toBeFalse()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Interrupted))->isPreSendFailure())->toBeFalse()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Connection, curlCode: 0))->isPreSendFailure())->toBeFalse()
        ->and((new ProviderTransportOutcome($callId, null, null, ProviderTransportFailure::Tls, wireBytes: 128))->isPreSendFailure())->toBeFalse()
        ->and((new ProviderTransportOutcome($callId, 502, '{}', null))->isPreSendFailure())->toBeFalse();

    $withPartialHead = AttemptResult::failed(
        TransportFailure::ProxyConnect,
        partialHead: new HttpResponseHead(502, []),
    );
    $outcome = new ProviderTransportOutcome(
        $callId, null, null, ProviderTransportFailure::ProxyConnect,
        responseHeadReceived: $withPartialHead->head !== null,
        transportAttachment: $withPartialHead,
    );
    expect($outcome->transportAttachment)->toBe($withPartialHead)
        ->and($outcome->responseHeadReceived)->toBeTrue()
        ->and($outcome->isPreSendFailure())->toBeFalse();
});

test('AgentHubJobClient::uploadFileStream формирует валидный RFC 7578 multipart, проверяет SHA-256 и отсекает несовпадения', function (): void {
    $client = new AgeltoAgentHubClient;
    $payload = str_repeat("Тестовый блок сметы\n", 5000);
    $expectedLen = strlen($payload);
    $expectedSha = hash('sha256', $payload);
    $fileUuid = (string) Str::uuid();

    $filename = "sm\"et\ra\n.pdf";
    $safeFilename = AgeltoAgentHubClient::sanitizeFilename($filename);
    $capturedBody = null;
    $capturedIsStream = false;
    $capturedType = null;
    $exchange = function (string $method, string $path, mixed $body, ?string $type) use (&$capturedBody, &$capturedIsStream, &$capturedType, $fileUuid, $expectedLen, $expectedSha, $safeFilename): Response {
        expect($method)->toBe('POST')->and($path)->toBe('/v1/files');
        $capturedIsStream = is_resource($body);
        $capturedBody = is_resource($body) ? stream_get_contents($body) : (string) $body;
        $capturedType = $type;

        return new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
            'id' => $fileUuid,
            'bytes' => $expectedLen,
            'sha256' => $expectedSha,
            'filename' => $safeFilename,
        ], JSON_THROW_ON_ERROR)));
    };

    $stream = fopen('php://temp', 'w+b');
    expect($stream)->not->toBeFalse();
    fwrite($stream, $payload);
    rewind($stream);

    try {
        $returnedId = $client->uploadFileStream($exchange, $filename, $stream, $expectedLen, $expectedSha);
        expect($returnedId)->toBe($fileUuid)
            ->and($capturedIsStream)->toBeTrue()
            ->and($capturedType)->toStartWith('multipart/form-data; boundary=agelto-')
            ->and($capturedBody)->toContain('name="purpose"')
            ->and($capturedBody)->toContain('user_data')
            ->and($capturedBody)->toContain('filename="sm_et_a_.pdf"')
            ->and($capturedBody)->toContain($payload);
    } finally {
        fclose($stream);
    }

    // Oversized stream rejected immediately before $exchange is called
    $oversizedStream = fopen('php://temp', 'w+b');
    expect($oversizedStream)->not->toBeFalse();
    fwrite($oversizedStream, $payload.'X');
    rewind($oversizedStream);
    $called = false;
    try {
        expect(fn () => $client->uploadFileStream(
            function () use (&$called): Response {
                $called = true;

                return new Response(new PsrResponse(201));
            },
            'smeta.pdf',
            $oversizedStream,
            $expectedLen,
            $expectedSha,
        ))->toThrow(OperationDenied::class, 'agenthub_upload_integrity_mismatch');
        expect($called)->toBeFalse();
    } finally {
        fclose($oversizedStream);
    }

    // Hash mismatch rejected
    $badHashStream = fopen('php://temp', 'w+b');
    expect($badHashStream)->not->toBeFalse();
    fwrite($badHashStream, $payload);
    rewind($badHashStream);
    try {
        expect(fn () => $client->uploadFileStream(
            $exchange,
            'smeta.pdf',
            $badHashStream,
            $expectedLen,
            str_repeat('0', 64),
        ))->toThrow(OperationDenied::class, 'agenthub_upload_integrity_mismatch');
    } finally {
        fclose($badHashStream);
    }

    // Legacy uploadFile() still works identically
    $legacyExchange = fn (): Response => new Response(new PsrResponse(201, ['Content-Type' => 'application/json'], json_encode([
        'id' => $fileUuid,
        'bytes' => $expectedLen,
        'sha256' => $expectedSha,
        'filename' => 'smeta.pdf',
    ], JSON_THROW_ON_ERROR)));
    $legacyId = $client->uploadFile($legacyExchange, 'smeta.pdf', $payload);
    expect($legacyId)->toBe($fileUuid);
});

test('ReceiptStore сохраняет неизменяемость, проверку канонического JSON и fast-fail при несовпадении pinned hash', function (): void {
    $period = FinancialFixtures::reset();
    [, , , , $operation] = FinancialFixtures::authorized($period);
    FinancialFixtures::claim($operation);
    $call = app(RequestRepository::class)->get($operation->physicalCallId);
    $store = app(ReceiptStore::class);

    $verified = $store->put($call, 200, FinancialFixtures::body());
    $inspected = $store->inspect($call);
    expect($inspected)->not->toBeNull()
        ->and($inspected->hash)->toBe($verified->hash);

    // Pinned hash mismatch fails before JSON decoding
    $path = Storage::disk($call->receiptDisk)->path($call->receiptUploadKey);
    file_put_contents($path, '{corrupted-not-json');
    DB::transaction(fn () => app(RequestRepository::class)->acceptReceiptLocked($verified));
    $pinnedCall = app(RequestRepository::class)->get($operation->physicalCallId);
    expect(fn () => $store->inspect($pinnedCall))->toThrow(ReceiptUnavailable::class, 'Pinned receipt hash mismatch.');
});

test('AgentHubAsyncGeneration::jitteredDelay остаётся в заданных пределах разброса', function (): void {
    $async = app(AgentHubAsyncGeneration::class);
    $method = new ReflectionMethod(AgentHubAsyncGeneration::class, 'jitteredDelay');

    $samples = [];
    for ($i = 0; $i < 40; $i++) {
        $delay = $method->invoke($async, 100, 3600);
        expect($delay)->toBeGreaterThanOrEqual(80)->toBeLessThanOrEqual(120);
        $samples[$delay] = true;
    }
    expect(count($samples))->toBeGreaterThan(3);

    // Small base=1 clamps safely without error
    for ($i = 0; $i < 10; $i++) {
        expect($method->invoke($async, 1, 60))->toBe(1);
    }
});

test('UntrustedDocumentSanitizer::sanitize удаляет zero-width символы и BOM без повреждения текста', function (): void {
    $sanitizer = new UntrustedDocumentSanitizer;
    $dirty = "Раз\u{200B}дел\u{200C} 1\u{200D}: См\u{2060}ета\u{FEFF}\t100\nСтрока 2";

    expect($sanitizer->sanitize($dirty))->toBe("Раздел 1: Смета\t100\nСтрока 2");
});
