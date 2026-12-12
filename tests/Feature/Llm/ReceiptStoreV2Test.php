<?php

declare(strict_types=1);

use Aws\CommandInterface;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use ControLlm\Application\Execution\ReceiptPolicies;
use ControLlm\Application\Execution\ReceiptStore;
use ControLlm\Application\Providers\OpenAiReceiptPolicy;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Configuration\ReceiptsOptions;
use ControLlm\Domain\Dto\Requests\ProviderCall;
use ControLlm\Errors\OperationDenied;
use ControLlm\Errors\ReceiptUnavailable;
use ControLlm\Infrastructure\Repositories\Request\RequestRepository;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\AwsS3V3\AwsS3V3Adapter as FlysystemS3Adapter;
use League\Flysystem\Filesystem;
use Psr\Http\Message\RequestInterface;
use Tests\Support\ProcessCore\FinancialFixtures;

pest()->group('provider-financial-ledger', 'analysis-execution');

test('ReceiptStore v2 сжимает конверт через gzip при явном выборе, безопасно кодирует non-UTF-8 в base64 и читает legacy v1', function (): void {
    $period = FinancialFixtures::reset();
    [, , , , $operation] = FinancialFixtures::authorized($period);
    FinancialFixtures::claim($operation);
    $baseCall = app(RequestRepository::class)->get($operation->physicalCallId);
    $call = new ProviderCall(
        authorization: $baseCall->authorization,
        purpose: $baseCall->purpose,
        recipeHash: $baseCall->recipeHash,
        inputHash: $baseCall->inputHash,
        context: $baseCall->context,
        currency: $baseCall->currency,
        periodId: $baseCall->periodId,
        upperBound: $baseCall->upperBound,
        requestState: $baseCall->requestState,
        claimed: $baseCall->claimed,
        receiptId: $baseCall->receiptId,
        receiptDisk: 'local',
        receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId, useZstd: false),
        receiptHash: null,
        outcome: $baseCall->outcome,
        recordedAssessment: null,
    );

    expect($call->receiptUploadKey)->toStartWith('llm-receipts/v2/')
        ->and($call->receiptUploadKey)->toEndWith('.json.gz')
        ->and($call->receiptDisk)->toBe('local');

    // Non-UTF-8 502 HTML payload
    app(ReceiptPolicies::class)->register('fixture-provider', new OpenAiReceiptPolicy);
    $nonUtf8Body = "\xFF\xFE<html><body>502 Bad Gateway \x80\x81</body></html>";
    $store = app(ReceiptStore::class);

    $verified = $store->put($call, 502, $nonUtf8Body, ['Retry-After' => '15']);
    $rawStored = Storage::disk($call->receiptDisk)->get($call->receiptUploadKey);
    assert(is_string($rawStored));

    expect(str_starts_with($rawStored, "\x1f\x8b"))->toBeTrue();

    $decodedEnvelope = json_decode((string) gzdecode($rawStored), true, flags: JSON_THROW_ON_ERROR);
    expect($decodedEnvelope['receipt_schema_version'])->toBe(2)
        ->and($decodedEnvelope['body_encoding'])->toBe('base64')
        ->and($decodedEnvelope['content_encoding'])->toBe('gzip')
        ->and($decodedEnvelope['raw_body_sha256'])->toBe(hash('sha256', $nonUtf8Body))
        ->and($decodedEnvelope['body'])->toBe(base64_encode($nonUtf8Body));

    $inspected = $store->inspect($call);
    expect($inspected)->not->toBeNull()
        ->and($inspected->body)->toBe($nonUtf8Body)
        ->and($inspected->hash)->toBe($verified->hash)
        ->and($inspected->status)->toBe(502);

    // Backward compatibility: inspect() transparently reads uncompressed v1 envelope.
    $v1Call = new ProviderCall(
        authorization: $call->authorization,
        purpose: $call->purpose,
        recipeHash: $call->recipeHash,
        inputHash: $call->inputHash,
        context: $call->context,
        currency: $call->currency,
        periodId: $call->periodId,
        upperBound: $call->upperBound,
        requestState: $call->requestState,
        claimed: $call->claimed,
        receiptId: $call->receiptId,
        receiptDisk: 'local',
        receiptUploadKey: 'llm/receipts/'.$call->authorization->physicalCallId.'/response',
        receiptHash: null,
        outcome: $call->outcome,
        recordedAssessment: null,
    );
    $v1Envelope = CanonicalJson::encode([
        'version' => 1,
        'physical_call_id' => $v1Call->authorization->physicalCallId,
        'logical_request_id' => $v1Call->authorization->logicalRequestId,
        'request_epoch' => $v1Call->authorization->requestEpoch,
        'send_authorization_token' => $v1Call->authorization->sendAuthorizationToken,
        'purpose' => $v1Call->purpose->value,
        'status' => 200,
        'body' => FinancialFixtures::body(),
    ]);
    Storage::disk('local')->put($v1Call->receiptUploadKey, $v1Envelope);

    // Re-register fixture-provider default policy for v1 inspect below
    app(ReceiptPolicies::class)->register('fixture-provider', new FinancialFixtures);
    $v1Inspected = $store->inspect($v1Call);
    expect($v1Inspected)->not->toBeNull()
        ->and($v1Inspected->body)->toBe(FinancialFixtures::body())
        ->and($v1Inspected->hash)->toBe(hash('sha256', $v1Envelope));

    // Backward compatibility: inspect() transparently reads gzip-compressed v1 envelope at a legacy key.
    $v1GzBytes = gzencode($v1Envelope, 6);
    assert(is_string($v1GzBytes));
    $v1GzCall = new ProviderCall(
        authorization: $call->authorization,
        purpose: $call->purpose,
        recipeHash: $call->recipeHash,
        inputHash: $call->inputHash,
        context: $call->context,
        currency: $call->currency,
        periodId: $call->periodId,
        upperBound: $call->upperBound,
        requestState: $call->requestState,
        claimed: $call->claimed,
        receiptId: $call->receiptId,
        receiptDisk: 'local',
        receiptUploadKey: 'llm/receipts/'.$call->authorization->physicalCallId.'/response.gz',
        receiptHash: null,
        outcome: $call->outcome,
        recordedAssessment: null,
    );
    Storage::disk('local')->put($v1GzCall->receiptUploadKey, $v1GzBytes);
    $v1GzInspected = $store->inspect($v1GzCall);
    expect($v1GzInspected)->not->toBeNull()
        ->and($v1GzInspected->body)->toBe(FinancialFixtures::body())
        ->and($v1GzInspected->hash)->toBe(hash('sha256', $v1GzBytes));
});

test('ReceiptStore v2 поддерживает zstd codec (.json.zst) и S3 PutObject с IfNoneMatch=*', function (): void {
    $period = FinancialFixtures::reset();
    [, , , , $operation] = FinancialFixtures::authorized($period);
    FinancialFixtures::claim($operation);
    $baseCall = app(RequestRepository::class)->get($operation->physicalCallId);

    // 1. Zstd frame codec path
    $zstdMagic = "\x28\xb5\x2f\xfd";
    $zstdStore = new ReceiptStore(
        policies: app(ReceiptPolicies::class),
        zstdCompressor: static fn (string $raw): string => $zstdMagic.gzencode($raw, 6),
        zstdDecompressor: static fn (string $compressed): string => (string) gzdecode(substr($compressed, 4)),
    );
    $zstdCall = new ProviderCall(
        authorization: $baseCall->authorization,
        purpose: $baseCall->purpose,
        recipeHash: $baseCall->recipeHash,
        inputHash: $baseCall->inputHash,
        context: $baseCall->context,
        currency: $baseCall->currency,
        periodId: $baseCall->periodId,
        upperBound: $baseCall->upperBound,
        requestState: $baseCall->requestState,
        claimed: $baseCall->claimed,
        receiptId: $baseCall->receiptId,
        receiptDisk: 'local',
        receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId, useZstd: true),
        receiptHash: null,
        outcome: $baseCall->outcome,
        recordedAssessment: null,
    );
    expect($zstdCall->receiptUploadKey)->toEndWith('.json.zst');

    $zstdVerified = $zstdStore->put($zstdCall, 200, FinancialFixtures::body());
    $zstdRaw = Storage::disk('local')->get($zstdCall->receiptUploadKey);
    assert(is_string($zstdRaw));
    expect(str_starts_with($zstdRaw, $zstdMagic))->toBeTrue()
        ->and($zstdStore->inspect($zstdCall)?->body)->toBe(FinancialFixtures::body())
        ->and($zstdStore->inspect($zstdCall)?->hash)->toBe($zstdVerified->hash);

    // 2. S3 AwsS3V3Adapter conditional immutability (IfNoneMatch: '*') + 412 conflict check
    $s3Objects = [];
    $mockHandler = new MockHandler;
    $s3Handler = function (CommandInterface $cmd, RequestInterface $request) use (&$s3Objects, &$s3Handler, $mockHandler): Result|S3Exception {
        $mockHandler->append($s3Handler);
        $name = $cmd->getName();
        $key = (string) ($cmd['Key'] ?? '');

        if ($name === 'PutObject') {
            expect($cmd['IfNoneMatch'])->toBe('*')
                ->and($cmd['ContentType'])->toBe('application/json')
                ->and($cmd['ContentEncoding'])->toBe('gzip')
                ->and($cmd['ServerSideEncryption'])->toBe('AES256')
                ->and($cmd['Bucket'])->toBe('agelto-receipts')
                ->and($key)->toStartWith('tenant/llm-receipts/v2/');

            if (isset($s3Objects[$key])) {
                return new S3Exception('PreconditionFailed', $cmd, ['code' => 'PreconditionFailed', 'message' => 'Already exists']);
            }
            $body = $cmd['Body'];
            $s3Objects[$key] = is_resource($body) ? (string) stream_get_contents($body) : (string) $body;

            return new Result(['ETag' => '"fixture"']);
        }
        if ($name === 'HeadObject') {
            if (! isset($s3Objects[$key])) {
                return new S3Exception('NotFound', $cmd, ['code' => 'NotFound', 'message' => 'Missing']);
            }

            return new Result(['ContentLength' => strlen($s3Objects[$key]), 'ContentType' => 'application/json']);
        }
        if ($name === 'GetObject') {
            if (! isset($s3Objects[$key])) {
                return new S3Exception('NoSuchKey', $cmd, ['code' => 'NoSuchKey', 'message' => 'Missing']);
            }

            return new Result(['Body' => Utils::streamFor($s3Objects[$key]), 'ContentLength' => strlen($s3Objects[$key])]);
        }

        throw new RuntimeException('Unexpected S3 command: '.$name);
    };
    $mockHandler->append($s3Handler);

    $s3Client = new S3Client([
        'region' => 'us-east-1',
        'version' => 'latest',
        'credentials' => ['key' => 'fixture-key', 'secret' => 'fixture-secret'],
        'handler' => $mockHandler,
    ]);

    $flyAdapter = new FlysystemS3Adapter($s3Client, 'agelto-receipts', 'tenant');
    $driver = new Filesystem($flyAdapter);
    $s3Disk = new AwsS3V3Adapter($driver, $flyAdapter, [
        'bucket' => 'agelto-receipts',
        'root' => 'tenant',
        'options' => ['ServerSideEncryption' => 'AES256'],
    ], $s3Client);

    Storage::set('s3', $s3Disk);

    $s3Call = new ProviderCall(
        authorization: $baseCall->authorization,
        purpose: $baseCall->purpose,
        recipeHash: $baseCall->recipeHash,
        inputHash: $baseCall->inputHash,
        context: $baseCall->context,
        currency: $baseCall->currency,
        periodId: $baseCall->periodId,
        upperBound: $baseCall->upperBound,
        requestState: $baseCall->requestState,
        claimed: $baseCall->claimed,
        receiptId: $baseCall->receiptId,
        receiptDisk: 's3',
        receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId, useZstd: false),
        receiptHash: null,
        outcome: $baseCall->outcome,
        recordedAssessment: null,
    );

    $store = app(ReceiptStore::class);
    $s3Receipt = $store->put($s3Call, 200, FinancialFixtures::body());
    expect($store->inspect($s3Call)?->hash)->toBe($s3Receipt->hash);

    // Repeating put with identical payload succeeds idempotently (412 PreconditionFailed -> hash matches)
    expect($store->put($s3Call, 200, FinancialFixtures::body())->hash)->toBe($s3Receipt->hash);

    // Repeating put with DIFFERENT payload at same key throws immutable_receipt_conflict!
    expect(fn () => $store->put($s3Call, 500, 'different-body'))
        ->toThrow(OperationDenied::class, 'immutable_receipt_conflict');

    // The host selects the disk through ControLlm options, including in production.
    expect(ReceiptStore::resolveDisk(app(ReceiptsOptions::class)))->toBe('local')
        ->and(ReceiptStore::resolveDisk(new ReceiptsOptions(disk: 's3')))->toBe('s3');

    // Verify zstd frame without ext-zstd/zstd binary throws ReceiptUnavailable cleanly
    if (! ReceiptStore::supportsZstd()) {
        $noZstdStore = new ReceiptStore(app(ReceiptPolicies::class));
        expect(fn () => $noZstdStore->inspect($zstdCall))->toThrow(ReceiptUnavailable::class);
    }
});

test('ReceiptStore::decompressZstd проверяет RFC 8878 заголовок и ограничивает потоковую декомпрессию ДО полной аллокации', function (): void {
    $period = FinancialFixtures::reset();
    [, , , , $operation] = FinancialFixtures::authorized($period);
    FinancialFixtures::claim($operation);
    $baseCall = app(RequestRepository::class)->get($operation->physicalCallId);

    // Helper: builds a valid RFC 8878 zstd frame with Raw_Block (Block_Type=0)
    $buildRfc8878RawFrame = static function (string $payload, ?int $declaredFcs = null): string {
        $magic = "\x28\xb5\x2f\xfd";
        if ($declaredFcs !== null) {
            // Single_Segment=1, FCS_Flag=2 (4-byte uint32 LE) => FHD = (2 << 6) | (1 << 5) = 0xA0
            $header = $magic.chr(0xA0).pack('V', $declaredFcs);
        } else {
            // Single_Segment=0, FCS_Flag=0 (no Frame_Content_Size in header), Window_Descriptor=0x00
            $header = $magic.chr(0x00).chr(0x00);
        }

        $blocks = '';
        $offset = 0;
        $total = strlen($payload);
        do {
            $chunk = substr($payload, $offset, 16384);
            $offset += strlen($chunk);
            $last = $offset >= $total ? 1 : 0;
            $blockHeaderVal = (strlen($chunk) << 3) | (0 << 1) | $last; // Block_Type=0 (Raw)
            $blocks .= substr(pack('V', $blockHeaderVal), 0, 3).$chunk;
        } while ($offset < $total);

        return $header.$blocks;
    };

    // Helper: builds a valid RFC 8878 zstd frame with RLE_Block (Block_Type=1) whose compressed size is tiny.
    $buildRfc8878RleFrame = static function (string $byte, int $totalBytes): string {
        $header = "\x28\xb5\x2f\xfd".chr(0x00).chr(0x00);
        $blocks = '';
        $remaining = $totalBytes;
        while ($remaining > 0) {
            $blockSize = min(128000, $remaining);
            $remaining -= $blockSize;
            $last = $remaining === 0 ? 1 : 0;
            $blockHeaderVal = ($blockSize << 3) | (1 << 1) | $last; // Block_Type=1 (RLE)
            $blocks .= substr(pack('V', $blockHeaderVal), 0, 3).$byte[0];
        }

        return $header.$blocks;
    };

    $rawBody = FinancialFixtures::body();
    $envelopeJson = CanonicalJson::encode([
        'receipt_schema_version' => 2,
        'physical_call_id' => $baseCall->authorization->physicalCallId,
        'logical_request_id' => $baseCall->authorization->logicalRequestId,
        'request_epoch' => $baseCall->authorization->requestEpoch,
        'send_authorization_token' => $baseCall->authorization->sendAuthorizationToken,
        'purpose' => $baseCall->purpose->value,
        'status' => 200,
        'body_encoding' => 'utf8',
        'raw_body_sha256' => hash('sha256', $rawBody),
        'content_encoding' => 'zstd',
        'body' => $rawBody,
    ]);

    // 1) RFC 8878 header declaring Frame_Content_Size > MAX_ENVELOPE_BYTES is rejected BEFORE any decompression!
    $oversizedHeaderFrame = $buildRfc8878RawFrame('{}', ReceiptStore::MAX_ENVELOPE_BYTES + 1);
    $headerBombCall = new ProviderCall(
        authorization: $baseCall->authorization,
        purpose: $baseCall->purpose,
        recipeHash: $baseCall->recipeHash,
        inputHash: $baseCall->inputHash,
        context: $baseCall->context,
        currency: $baseCall->currency,
        periodId: $baseCall->periodId,
        upperBound: $baseCall->upperBound,
        requestState: $baseCall->requestState,
        claimed: $baseCall->claimed,
        receiptId: $baseCall->receiptId,
        receiptDisk: 'local',
        receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId.'-hdr', useZstd: true),
        receiptHash: null,
        outcome: $baseCall->outcome,
        recordedAssessment: null,
    );
    Storage::disk('local')->put($headerBombCall->receiptUploadKey, $oversizedHeaderFrame);

    $decompressorInvoked = false;
    $headerCheckStore = new ReceiptStore(
        policies: app(ReceiptPolicies::class),
        zstdDecompressor: static function (string $bytes) use (&$decompressorInvoked): string {
            $decompressorInvoked = true;

            return $bytes;
        },
    );
    expect(fn () => $headerCheckStore->inspect($headerBombCall))
        ->toThrow(ReceiptUnavailable::class, 'Receipt exceeds bounded codec.')
        ->and($decompressorInvoked)->toBeFalse();

    // 2) Streaming proc_open chunk reader: decodes a valid RFC 8878 frame AND kills oversized streams mid-flight BEFORE full allocation.
    $startedMarker = tempnam(sys_get_temp_dir(), 'zstd_started_');
    assert(is_string($startedMarker));
    @unlink($startedMarker);

    $scriptPath = tempnam(sys_get_temp_dir(), 'zstd_rfc8878_');
    assert(is_string($scriptPath));
    file_put_contents($scriptPath, sprintf(<<<'PHP'
#!/usr/bin/env php
<?php
$marker = %s;
$in = stream_get_contents(STDIN);
if (strlen($in) < 6 || substr($in, 0, 4) !== "\x28\xb5\x2f\xfd") {
    fwrite(STDERR, "invalid zstd magic\n");
    exit(1);
}
file_put_contents($marker, "started\n");
$fhd = ord($in[4]);
$fcsFlag = ($fhd >> 6) & 0x03;
$singleSeg = ($fhd >> 5) & 0x01;
$didBytes = [0, 1, 2, 4][$fhd & 0x03];
$winBytes = $singleSeg ? 0 : 1;
$fcsBytes = match ($fcsFlag) { 0 => ($singleSeg ? 1 : 0), 1 => 2, 2 => 4, 3 => 8 };
$pos = 5 + $winBytes + $didBytes + $fcsBytes;
while ($pos + 3 <= strlen($in)) {
    $bh = unpack('V', substr($in, $pos, 3)."\x00")[1];
    $pos += 3;
    $last = $bh & 1;
    $type = ($bh >> 1) & 3;
    $size = $bh >> 3;
    if ($type === 0) {
        if ($pos + $size > strlen($in)) {
            exit(2);
        }
        fwrite(STDOUT, substr($in, $pos, $size));
        $pos += $size;
    } elseif ($type === 1) {
        if ($pos + 1 > strlen($in)) {
            exit(2);
        }
        $byte = $in[$pos];
        $pos += 1;
        for ($sent = 0; $sent < $size; $sent += 8192) {
            fwrite(STDOUT, str_repeat($byte, min(8192, $size - $sent)));
            fflush(STDOUT);
        }
    } else {
        exit(2);
    }
    fflush(STDOUT);
    if ($last === 1) {
        break;
    }
}
exit(0);
PHP, var_export($startedMarker, true)));
    chmod($scriptPath, 0755);

    try {
        $rfcFrame = $buildRfc8878RawFrame($envelopeJson, strlen($envelopeJson));
        $validCall = new ProviderCall(
            authorization: $baseCall->authorization,
            purpose: $baseCall->purpose,
            recipeHash: $baseCall->recipeHash,
            inputHash: $baseCall->inputHash,
            context: $baseCall->context,
            currency: $baseCall->currency,
            periodId: $baseCall->periodId,
            upperBound: $baseCall->upperBound,
            requestState: $baseCall->requestState,
            claimed: $baseCall->claimed,
            receiptId: $baseCall->receiptId,
            receiptDisk: 'local',
            receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId.'-rfc', useZstd: true),
            receiptHash: null,
            outcome: $baseCall->outcome,
            recordedAssessment: null,
        );
        Storage::disk('local')->put($validCall->receiptUploadKey, $rfcFrame);

        $streamStore = new ReceiptStore(
            policies: app(ReceiptPolicies::class),
            zstdBinary: $scriptPath,
            maxEnvelopeBytes: 65536,
        );
        expect($streamStore->inspect($validCall)?->body)->toBe($rawBody)
            ->and(is_file($startedMarker))->toBeTrue();

        @unlink($startedMarker);

        // Streamed COMPRESSED fixture (< 65536 stored bytes) WITHOUT Frame_Content_Size that expands beyond 65536 MUST start decoding and fail mid-stream!
        $unboundedStreamFrame = $buildRfc8878RleFrame('A', 200_000);
        expect(strlen($unboundedStreamFrame))->toBeLessThan(65536);

        $streamBombCall = new ProviderCall(
            authorization: $baseCall->authorization,
            purpose: $baseCall->purpose,
            recipeHash: $baseCall->recipeHash,
            inputHash: $baseCall->inputHash,
            context: $baseCall->context,
            currency: $baseCall->currency,
            periodId: $baseCall->periodId,
            upperBound: $baseCall->upperBound,
            requestState: $baseCall->requestState,
            claimed: $baseCall->claimed,
            receiptId: $baseCall->receiptId,
            receiptDisk: 'local',
            receiptUploadKey: ReceiptStore::uploadKeyFor($baseCall->authorization->physicalCallId.'-bomb', useZstd: true),
            receiptHash: null,
            outcome: $baseCall->outcome,
            recordedAssessment: null,
        );
        Storage::disk('local')->put($streamBombCall->receiptUploadKey, $unboundedStreamFrame);

        expect(fn () => $streamStore->inspect($streamBombCall))
            ->toThrow(ReceiptUnavailable::class, 'Receipt exceeds bounded codec.')
            ->and(is_file($startedMarker))->toBeTrue();

        // 3) Injected zstdDecompressor receives maxEnvelopeBytes and enforces output-bounded streaming BEFORE full allocation.
        $observedMaxBytes = null;
        $streamCallbackStore = new ReceiptStore(
            policies: app(ReceiptPolicies::class),
            zstdDecompressor: static function (string $bytes, int $maxBytes) use (&$observedMaxBytes) {
                $observedMaxBytes = $maxBytes;
                $s = fopen('php://temp', 'w+b');
                assert(is_resource($s));
                fwrite($s, str_repeat('B', 200_000));
                rewind($s);

                return $s;
            },
            maxEnvelopeBytes: 65536,
        );
        expect(fn () => $streamCallbackStore->inspect($streamBombCall))
            ->toThrow(ReceiptUnavailable::class, 'Receipt exceeds bounded codec.')
            ->and($observedMaxBytes)->toBe(65536);
    } finally {
        @unlink($scriptPath);
        @unlink($startedMarker);
    }
});

test('backup-objects.php принимает и валидирует как legacy llm/receipts/, так и сконфигурированный v2 prefix (llm-receipts/v2/)', function (): void {
    expect(ReceiptStore::resolvePrefix())->toBe('llm-receipts/v2');

    $exportRoot = sys_get_temp_dir().'/agelto_backup_v2_test_'.bin2hex(random_bytes(6));
    mkdir($exportRoot.'/local/llm/receipts', 0700, true);
    mkdir($exportRoot.'/local/llm-receipts/v2/2026/12', 0700, true);

    $v1Payload = '{"version":1}';
    $v2Payload = '{"receipt_schema_version":2}';
    $nonce = bin2hex(random_bytes(6));
    $v1Rel = 'llm/receipts/test-restore-v1-'.$nonce.'.json';
    $v2Rel = 'llm-receipts/v2/2026/12/test-restore-v2-'.$nonce.'.json.gz';
    file_put_contents($exportRoot.'/local/'.$v1Rel, $v1Payload);
    file_put_contents($exportRoot.'/local/'.$v2Rel, $v2Payload);

    $entries = [
        ['disk' => 'local', 'path' => $v1Rel, 'bytes' => strlen($v1Payload), 'sha256' => hash('sha256', $v1Payload)],
        ['disk' => 'local', 'path' => $v2Rel, 'bytes' => strlen($v2Payload), 'sha256' => hash('sha256', $v2Payload)],
    ];
    file_put_contents($exportRoot.'/objects.json', json_encode($entries, JSON_THROW_ON_ERROR));

    $restoredV1Path = storage_path('app/private/'.$v1Rel);
    $restoredV2Path = storage_path('app/private/'.$v2Rel);

    try {
        $cmd = sprintf(
            'AGELTO_BACKUP_EXPORT_ROOT=%s %s %s restore',
            escapeshellarg($exportRoot),
            escapeshellarg(PHP_BINARY),
            escapeshellarg(base_path('docker/host/backup/backup-objects.php')),
        );
        exec($cmd.' 2>&1', $out, $code);
        expect($code)->toBe(0)
            ->and(implode("\n", $out))->toContain('Restored current-state objects: 2')
            ->and(@file_get_contents($restoredV1Path))->toBe($v1Payload)
            ->and(@file_get_contents($restoredV2Path))->toBe($v2Payload);

        // Non-receipt local path MUST still be rejected by restore validation.
        mkdir($exportRoot.'/local/arbitrary', 0700, true);
        file_put_contents($exportRoot.'/local/arbitrary/bad.txt', 'bad');
        file_put_contents($exportRoot.'/objects.json', json_encode([
            ['disk' => 'local', 'path' => 'arbitrary/bad.txt', 'bytes' => 3, 'sha256' => hash('sha256', 'bad')],
        ], JSON_THROW_ON_ERROR));
        $badOut = [];
        $badCode = 0;
        exec($cmd.' 2>&1', $badOut, $badCode);
        expect($badCode)->not->toBe(0)
            ->and(implode("\n", $badOut))->toContain('Unsupported local disk restore path');
    } finally {
        @unlink($restoredV1Path);
        @unlink($restoredV2Path);
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($exportRoot, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($exportRoot);
    }
});
