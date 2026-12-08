<?php

declare(strict_types=1);

namespace App\Services\Llm\Execution;

use App\Dto\Llm\Requests\ProviderCall;
use App\Dto\Llm\Requests\ReceiptAssessment;
use App\Dto\Llm\Requests\VerifiedReceipt;
use App\Enums\Llm\ReceiptOutcome;
use App\Exceptions\Llm\OperationDenied;
use App\Exceptions\Llm\ReceiptUnavailable;
use App\Services\Llm\Schema\CanonicalJson;
use App\Support\Database\TransactionGuard;
use Aws\S3\Exception\S3Exception;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * ReceiptStore v2: S3/local immutable compressed receipts with non-UTF-8 base64 safety
 * and transparent backward-compatible v1/v2/gzip/zstd inspection. No object I/O under DB locks.
 */
final readonly class ReceiptStore
{
    public const int MAX_BYTES = 16_777_216;

    // AgentHub terminal receipts embed the remote receipt + JSON-escaped result string (up to 16 MiB, 36 MiB transport envelope).
    private const int MAX_AGENTHUB_TERMINAL_BODY_BYTES = 37_748_736;

    // JSON can expand each body byte to a six-byte escape (for example, \u0000).
    // Keep the accepted response bound unchanged while allowing its complete envelope.
    public const int MAX_ENVELOPE_BYTES = self::MAX_AGENTHUB_TERMINAL_BODY_BYTES * 6;

    private const string ZSTD_MAGIC = "\x28\xb5\x2f\xfd";

    private const string GZIP_MAGIC = "\x1f\x8b";

    /**
     * @param  (\Closure(string): string)|null  $zstdCompressor
     * @param  (\Closure(string, int=): mixed)|null  $zstdDecompressor
     */
    public function __construct(
        private ReceiptPolicies $policies,
        private ?\Closure $zstdCompressor = null,
        private ?\Closure $zstdDecompressor = null,
        private ?string $zstdBinary = null,
        private int $maxEnvelopeBytes = self::MAX_ENVELOPE_BYTES,
    ) {
        if ($maxEnvelopeBytes < 1 || $maxEnvelopeBytes > self::MAX_ENVELOPE_BYTES) {
            throw new \InvalidArgumentException('Invalid receipt envelope byte bound.');
        }
    }

    public static function resolveDisk(): string
    {
        $configured = config('llm.receipts.disk');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }

        return app()->environment('testing') ? 'local' : 's3';
    }

    public static function supportsZstd(): bool
    {
        return self::hasZstdExtension() || self::resolveZstdBinary() !== null;
    }

    private static function hasZstdExtension(): bool
    {
        return extension_loaded('zstd')
            && function_exists('zstd_compress')
            && function_exists('zstd_uncompress_init')
            && function_exists('zstd_uncompress_add');
    }

    private static function resolveZstdBinary(?string $configured = null): ?string
    {
        if (is_string($configured) && $configured !== '') {
            return is_file($configured) && is_executable($configured) ? $configured : null;
        }

        $fromConfig = config('llm.receipts.zstd_bin');
        if (is_string($fromConfig) && $fromConfig !== '' && is_file($fromConfig) && is_executable($fromConfig)) {
            return $fromConfig;
        }

        foreach (['/usr/bin/zstd', '/usr/local/bin/zstd', '/bin/zstd'] as $candidate) {
            if (is_file($candidate) && is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    public static function resolvePrefix(): string
    {
        $configuredPrefix = config('llm.receipts.prefix');
        $prefix = is_string($configuredPrefix) ? trim($configuredPrefix, '/') : 'llm-receipts/v2';

        return $prefix !== '' ? $prefix : 'llm-receipts/v2';
    }

    public static function uploadKeyFor(string $physicalCallId, ?bool $useZstd = null): string
    {
        $prefix = self::resolvePrefix().'/';
        $zstd = $useZstd ?? self::supportsZstd();
        $ext = $zstd ? '.json.zst' : '.json.gz';

        return $prefix.gmdate('Y/m').'/'.$physicalCallId.$ext;
    }

    /** @param array<string, string|list<string>> $headers */
    public function put(ProviderCall $call, int $status, string $body, array $headers = []): VerifiedReceipt
    {
        TransactionGuard::forbidActive('Receipt object I/O', null, 'Receipt object I/O is forbidden inside DB transactions.');
        if (! $call->claimed || $status < 100 || $status > 599 || strlen($body) > self::maxBodyBytesFor($call)) {
            throw new OperationDenied('invalid_receipt_capture');
        }

        $normalizedHeaders = self::normalizePersistedHeaders($headers);
        $isUtf8 = mb_check_encoding($body, 'UTF-8');
        $rawBodySha256 = hash('sha256', $body);
        $bodyEncoding = $isUtf8 ? 'utf8' : 'base64';
        $encodedBody = $isUtf8 ? $body : base64_encode($body);

        $useZstd = $this->canCompressZstd() && ! str_ends_with($call->receiptUploadKey, '.gz');
        $contentEncoding = $useZstd ? 'zstd' : 'gzip';

        $envelope = [
            'receipt_schema_version' => 2,
            'physical_call_id' => $call->authorization->physicalCallId,
            'logical_request_id' => $call->authorization->logicalRequestId,
            'request_epoch' => $call->authorization->requestEpoch,
            'send_authorization_token' => $call->authorization->sendAuthorizationToken,
            'purpose' => $call->purpose->value,
            'status' => $status,
            'body_encoding' => $bodyEncoding,
            'raw_body_sha256' => $rawBodySha256,
            'content_encoding' => $contentEncoding,
            'body' => $encodedBody,
        ];
        if ($normalizedHeaders !== []) {
            $envelope['headers'] = $normalizedHeaders;
        }

        $jsonBytes = CanonicalJson::encode($envelope);
        unset($envelope, $encodedBody);
        $compressedBytes = $this->compress($jsonBytes, $contentEncoding);
        $jsonBytes = '';
        $expectedHash = hash('sha256', $compressedBytes);

        $disk = Storage::disk($call->receiptDisk);
        $key = $call->receiptUploadKey;

        if ($disk instanceof AwsS3V3Adapter) {
            $this->putS3Conditional($disk, $key, $compressedBytes, $contentEncoding);
        } elseif ($disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $this->putLocalAtomic($disk, $key, $compressedBytes);
        } else {
            if (! $disk->exists($key) && ! $disk->put($key, $compressedBytes, [
                'IfNoneMatch' => '*',
                'ContentType' => 'application/json',
                'ContentEncoding' => $contentEncoding,
                'Metadata' => [
                    'content_encoding' => $contentEncoding,
                    'receipt_schema_version' => '2',
                ],
            ])) {
                throw new ReceiptUnavailable('Receipt immutable publish failed.');
            }
        }
        $compressedBytes = '';

        $verified = $this->inspect($call) ?? throw new ReceiptUnavailable('Receipt missing after put.');
        if ($verified->hash !== $expectedHash) {
            throw new OperationDenied('immutable_receipt_conflict');
        }

        return $verified;
    }

    public function inspect(ProviderCall $call): ?VerifiedReceipt
    {
        TransactionGuard::forbidActive('Receipt object I/O', null, 'Receipt object I/O is forbidden inside DB transactions.');
        try {
            $disk = Storage::disk($call->receiptDisk);
            if (! $disk->exists($call->receiptUploadKey)) {
                if ($call->receiptHash !== null) {
                    throw new ReceiptUnavailable('Pinned receipt object missing.');
                }

                return null;
            }
            if ($disk->size($call->receiptUploadKey) > $this->maxEnvelopeBytes) {
                throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
            }
            $storedBytes = $disk->get($call->receiptUploadKey);
            if (! is_string($storedBytes)) {
                throw new ReceiptUnavailable('Receipt read unavailable.');
            }
            if (strlen($storedBytes) > $this->maxEnvelopeBytes) {
                throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
            }
            if ($call->receiptHash === null && $disk->getAdapter() instanceof LocalFilesystemAdapter) {
                $this->syncDurablePath($disk->path(''), $disk->path($call->receiptUploadKey));
            }
        } catch (ReceiptUnavailable $failure) {
            throw $failure;
        } catch (\Throwable $failure) {
            throw new ReceiptUnavailable('Receipt storage unavailable.', previous: $failure);
        }

        $hash = hash('sha256', $storedBytes);
        if ($call->receiptHash !== null && $call->receiptHash !== $hash) {
            throw new ReceiptUnavailable('Pinned receipt hash mismatch.');
        }

        $jsonBytes = $this->decompress($storedBytes);
        $storedBytes = '';
        if (strlen($jsonBytes) > $this->maxEnvelopeBytes) {
            throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
        }

        try {
            $value = json_decode($jsonBytes, associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($value) || ! $call->claimed) {
                throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
            }

            if (($value['receipt_schema_version'] ?? null) === 2) {
                [$status, $rawBody, $persistedHeaders] = $this->decodeV2Envelope($value, $jsonBytes, $call);
            } elseif (($value['version'] ?? null) === 1) {
                [$status, $rawBody, $persistedHeaders] = $this->decodeV1Envelope($value, $jsonBytes, $call);
            } else {
                throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
            }
            $jsonBytes = '';

            $assessment = $call->recordedAssessment;
            if ($assessment === null) {
                $assessment = $this->policies->assess($call->context->provider, $call->purpose, $status, $rawBody, $persistedHeaders);
            } elseif ($persistedHeaders !== [] && $assessment->retryAfterSeconds === null && $assessment->outcome === ReceiptOutcome::NonbillableRetry) {
                $reassessed = $this->policies->assess($call->context->provider, $call->purpose, $status, $rawBody, $persistedHeaders);
                if ($reassessed->retryAfterSeconds !== null) {
                    $assessment = new ReceiptAssessment(
                        outcome: $assessment->outcome,
                        cost: $assessment->cost,
                        policyEvidence: $assessment->policyEvidence,
                        usage: $assessment->usage,
                        resolvedModelVersion: $assessment->resolvedModelVersion,
                        finishReason: $assessment->finishReason,
                        retryAfterSeconds: $reassessed->retryAfterSeconds,
                    );
                }
            }

            return new VerifiedReceipt($call, $hash, $status, $rawBody, $assessment);
        } catch (\JsonException $failure) {
            throw new ReceiptUnavailable('Partial receipt is not evidence.', previous: $failure);
        }
    }

    private static function maxBodyBytesFor(ProviderCall $call): int
    {
        return $call->context->provider === 'agenthub'
            ? self::MAX_AGENTHUB_TERMINAL_BODY_BYTES
            : self::MAX_BYTES;
    }

    public function verifyStorageContract(?string $diskName = null): void
    {
        TransactionGuard::forbidActive('Receipt object I/O', null, 'Receipt object I/O is forbidden inside DB transactions.');
        $resolvedDisk = $diskName ?? self::resolveDisk();
        $disk = Storage::disk($resolvedDisk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            $probeId = bin2hex(random_bytes(16));
            $key = self::resolvePrefix().'/.probe-'.$probeId;
            $payload = CanonicalJson::encode(['probe' => $probeId, 'seq' => 1]);
            if ($disk instanceof AwsS3V3Adapter) {
                $this->putS3Conditional($disk, $key, $payload, 'identity');
                if ($disk->get($key) !== $payload) {
                    throw new ReceiptUnavailable('Receipt S3 probe verification failed.');
                }
            } else {
                $disk->put($key, $payload);
            }
            $disk->delete($key);

            return;
        }

        $probeId = bin2hex(random_bytes(16));
        $dir = 'llm/receipts';
        $key = $dir.'/.probe-'.$probeId;
        $temp1 = null;
        $temp2 = null;
        $targetPath = null;
        try {
            if (! $disk->makeDirectory($dir)) {
                throw new ReceiptUnavailable('Receipt directory unavailable.');
            }
            $targetPath = $disk->path($key);
            $payload1 = CanonicalJson::encode(['probe' => $probeId, 'seq' => 1]);
            $temp1 = $this->writeDurableTemp(dirname($targetPath), '.probe-tmp-', $payload1);
            if (! @link($temp1, $targetPath) || ! is_file($targetPath)) {
                throw new ReceiptUnavailable('Receipt immutable publish failed.');
            }

            $payload2 = CanonicalJson::encode(['probe' => $probeId, 'seq' => 2]);
            $temp2 = $this->writeDurableTemp(dirname($targetPath), '.probe-tmp-', $payload2);
            if (@link($temp2, $targetPath) !== false || file_get_contents($targetPath) !== $payload1) {
                throw new ReceiptUnavailable('Receipt disk violated create-if-absent immutability.');
            }

            $this->syncDurablePath($disk->path(''), $targetPath);
        } finally {
            foreach ([$temp1, $temp2, $targetPath] as $cleanupPath) {
                if (is_string($cleanupPath) && is_file($cleanupPath)) {
                    @unlink($cleanupPath);
                }
            }
        }
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array{0: int, 1: string, 2: array<string, list<string>>}
     */
    private function decodeV1Envelope(array $value, string $jsonBytes, ProviderCall $call): array
    {
        if (($value['physical_call_id'] ?? null) !== $call->authorization->physicalCallId
            || ($value['logical_request_id'] ?? null) !== $call->authorization->logicalRequestId
            || ($value['request_epoch'] ?? null) !== $call->authorization->requestEpoch
            || ($value['send_authorization_token'] ?? null) !== $call->authorization->sendAuthorizationToken
            || ($value['purpose'] ?? null) !== $call->purpose->value
            || ! is_int($value['status'] ?? null)
            || ! is_string($value['body'] ?? null)
            || $value['status'] < 100
            || $value['status'] > 599
            || strlen($value['body']) > self::maxBodyBytesFor($call)
            || CanonicalJson::encode($value) !== $jsonBytes) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }
        $expectedFieldCount = array_key_exists('headers', $value) ? 9 : 8;
        if (count($value) !== $expectedFieldCount) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }
        $headers = self::extractPersistedHeaders($value['headers'] ?? null);
        if ($expectedFieldCount === 9 && $headers === null) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }

        return [$value['status'], $value['body'], $headers ?? []];
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array{0: int, 1: string, 2: array<string, list<string>>}
     */
    private function decodeV2Envelope(array $value, string $jsonBytes, ProviderCall $call): array
    {
        if (($value['physical_call_id'] ?? null) !== $call->authorization->physicalCallId
            || ($value['logical_request_id'] ?? null) !== $call->authorization->logicalRequestId
            || ($value['request_epoch'] ?? null) !== $call->authorization->requestEpoch
            || ($value['send_authorization_token'] ?? null) !== $call->authorization->sendAuthorizationToken
            || ($value['purpose'] ?? null) !== $call->purpose->value
            || ! is_int($value['status'] ?? null)
            || $value['status'] < 100
            || $value['status'] > 599
            || ! in_array($value['body_encoding'] ?? null, ['utf8', 'base64'], true)
            || ! in_array($value['content_encoding'] ?? null, ['zstd', 'gzip', 'identity'], true)
            || ! is_string($value['raw_body_sha256'] ?? null)
            || preg_match('/^[0-9a-f]{64}$/', $value['raw_body_sha256']) !== 1
            || ! is_string($value['body'] ?? null)
            || CanonicalJson::encode($value) !== $jsonBytes) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }

        $expectedFieldCount = array_key_exists('headers', $value) ? 12 : 11;
        if (count($value) !== $expectedFieldCount) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }
        $headers = self::extractPersistedHeaders($value['headers'] ?? null);
        if ($expectedFieldCount === 12 && $headers === null) {
            throw new ReceiptUnavailable('Receipt identity/codec mismatch.');
        }

        if ($value['body_encoding'] === 'base64') {
            $rawBody = base64_decode($value['body'], strict: true);
            if (! is_string($rawBody)) {
                throw new ReceiptUnavailable('Receipt base64 body corrupt.');
            }
        } else {
            $rawBody = $value['body'];
        }

        if (strlen($rawBody) > self::maxBodyBytesFor($call) || hash('sha256', $rawBody) !== $value['raw_body_sha256']) {
            throw new ReceiptUnavailable('Receipt body hash/size mismatch.');
        }

        return [$value['status'], $rawBody, $headers ?? []];
    }

    /** An explicitly injected binary takes precedence over the extension. */
    private function usesZstdExtension(): bool
    {
        return $this->zstdBinary === null && self::hasZstdExtension();
    }

    private function canCompressZstd(): bool
    {
        return $this->zstdCompressor !== null
            || $this->usesZstdExtension()
            || self::resolveZstdBinary($this->zstdBinary) !== null;
    }

    private function compress(string $jsonBytes, string $contentEncoding): string
    {
        if ($contentEncoding === 'zstd') {
            if ($this->zstdCompressor !== null) {
                $compressed = ($this->zstdCompressor)($jsonBytes);
            } elseif ($this->usesZstdExtension()) {
                $compressed = zstd_compress($jsonBytes);
            } elseif (($binary = self::resolveZstdBinary($this->zstdBinary)) !== null) {
                $compressed = $this->runZstdProcess($binary, ['-q', '-c', '-'], $jsonBytes, $this->maxEnvelopeBytes);
            } else {
                throw new ReceiptUnavailable('Zstd compression unavailable.');
            }
            if (! is_string($compressed) || $compressed === '') {
                throw new ReceiptUnavailable('Receipt zstd compression failed.');
            }

            return $compressed;
        }

        $compressed = gzencode($jsonBytes, 6);
        if (! is_string($compressed) || $compressed === '') {
            throw new ReceiptUnavailable('Receipt gzip compression failed.');
        }

        return $compressed;
    }

    private function decompress(string $storedBytes): string
    {
        if (str_starts_with($storedBytes, self::ZSTD_MAGIC)) {
            return $this->decompressZstd($storedBytes);
        }

        if (str_starts_with($storedBytes, self::GZIP_MAGIC)) {
            $decoded = @gzdecode($storedBytes, $this->maxEnvelopeBytes);
            if (! is_string($decoded)) {
                throw new ReceiptUnavailable('Receipt gzip decompression failed.');
            }
            if (strlen($decoded) > $this->maxEnvelopeBytes) {
                throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
            }

            return $decoded;
        }

        return $storedBytes;
    }

    private function decompressZstd(string $storedBytes): string
    {
        $this->assertBoundedZstdFrameHeader($storedBytes);

        if ($this->zstdDecompressor !== null) {
            $decoded = ($this->zstdDecompressor)($storedBytes, $this->maxEnvelopeBytes);
            if (is_resource($decoded)) {
                return $this->readBoundedStream($decoded, $this->maxEnvelopeBytes);
            }
            if (! is_string($decoded) || $decoded === '') {
                throw new ReceiptUnavailable('Receipt zstd decompression failed.');
            }
            if (strlen($decoded) > $this->maxEnvelopeBytes) {
                throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
            }

            return $decoded;
        }

        if ($this->usesZstdExtension()) {
            $zstdInit = self::resolveExtensionCallable('zstd_uncompress_init');
            $zstdAdd = self::resolveExtensionCallable('zstd_uncompress_add');
            if ($zstdInit !== null && $zstdAdd !== null) {
                $ctx = @$zstdInit();
                if ($ctx === false) {
                    throw new ReceiptUnavailable('Receipt zstd decompression failed.');
                }

                $chunks = [];
                $totalBytes = 0;
                $length = strlen($storedBytes);
                for ($offset = 0; $offset < $length; $offset += 256) {
                    $piece = @$zstdAdd($ctx, substr($storedBytes, $offset, 256));
                    if (! is_string($piece)) {
                        throw new ReceiptUnavailable('Receipt zstd decompression failed.');
                    }
                    $pieceLen = strlen($piece);
                    if ($totalBytes + $pieceLen > $this->maxEnvelopeBytes) {
                        $chunks = [];
                        unset($piece, $ctx);

                        throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
                    }
                    $totalBytes += $pieceLen;
                    if ($pieceLen > 0) {
                        $chunks[] = $piece;
                    }
                }
                $tail = @$zstdAdd($ctx, '');
                if (! is_string($tail)) {
                    throw new ReceiptUnavailable('Receipt zstd decompression failed.');
                }
                if ($totalBytes + strlen($tail) > $this->maxEnvelopeBytes) {
                    $chunks = [];
                    unset($tail, $ctx);

                    throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
                }
                if ($tail !== '') {
                    $chunks[] = $tail;
                }

                return implode('', $chunks);
            }
        }

        $binary = self::resolveZstdBinary($this->zstdBinary);
        if ($binary !== null) {
            return $this->runZstdProcess($binary, ['-dc', '--'], $storedBytes, $this->maxEnvelopeBytes);
        }

        throw new ReceiptUnavailable('Zstd decompression unavailable.');
    }

    /** @param resource $stream */
    private function readBoundedStream($stream, int $maxOutputBytes): string
    {
        $chunks = [];
        $totalBytes = 0;
        try {
            while (! feof($stream)) {
                $limit = min(8192, max(1, $maxOutputBytes - $totalBytes + 1));
                $piece = @fread($stream, $limit);
                if ($piece === false || ($piece === '' && ! feof($stream))) {
                    throw new ReceiptUnavailable('Receipt zstd decompression failed.');
                }
                if ($piece === '') {
                    continue;
                }
                $pieceLen = strlen($piece);
                if ($totalBytes + $pieceLen > $maxOutputBytes) {
                    $chunks = [];

                    throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
                }
                $totalBytes += $pieceLen;
                $chunks[] = $piece;
            }
        } finally {
            if (is_resource($stream)) {
                @fclose($stream);
            }
        }

        if ($totalBytes === 0) {
            throw new ReceiptUnavailable('Receipt zstd decompression failed.');
        }

        return implode('', $chunks);
    }

    /** @return (\Closure(mixed...): mixed)|null */
    private static function resolveExtensionCallable(string $functionName): ?\Closure
    {
        return function_exists($functionName)
            ? \Closure::fromCallable($functionName)
            : null;
    }

    private function assertBoundedZstdFrameHeader(string $storedBytes): void
    {
        if (strlen($storedBytes) < 5 || ! str_starts_with($storedBytes, self::ZSTD_MAGIC)) {
            throw new ReceiptUnavailable('Receipt zstd frame invalid.');
        }

        $fhd = ord($storedBytes[4]);
        $fcsFlag = ($fhd >> 6) & 0x03;
        $singleSegment = ($fhd >> 5) & 0x01;
        $didFlag = $fhd & 0x03;

        $didBytes = match ($didFlag) {
            0 => 0,
            1 => 1,
            2 => 2,
            3 => 4,
        };
        $windowBytes = $singleSegment === 1 ? 0 : 1;
        $fcsBytes = match ($fcsFlag) {
            0 => $singleSegment === 1 ? 1 : 0,
            1 => 2,
            2 => 4,
            3 => 8,
        };

        $fcsOffset = 5 + $windowBytes + $didBytes;
        if (strlen($storedBytes) < $fcsOffset + $fcsBytes) {
            throw new ReceiptUnavailable('Receipt zstd frame truncated.');
        }
        if ($fcsBytes === 0) {
            return;
        }

        $slice = substr($storedBytes, $fcsOffset, $fcsBytes);
        $declaredSize = match ($fcsBytes) {
            1 => ord($slice),
            2 => (($u = unpack('v', $slice)) !== false && is_int($u[1] ?? null)) ? $u[1] + 256 : -1,
            4 => (($u = unpack('V', $slice)) !== false && is_int($u[1] ?? null)) ? $u[1] : -1,
            8 => (($u = unpack('P', $slice)) !== false && is_int($u[1] ?? null)) ? $u[1] : -1,
        };

        if ($declaredSize < 0 || $declaredSize > $this->maxEnvelopeBytes) {
            throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
        }
    }

    /** @param list<string> $args */
    private function runZstdProcess(string $binary, array $args, string $input, int $maxOutputBytes): string
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = @proc_open([$binary, ...$args], $descriptors, $pipes);
        if (! is_resource($process)) {
            throw new ReceiptUnavailable('Receipt zstd process unavailable.');
        }

        $stdin = $pipes[0];
        $stdout = $pipes[1];
        $stderr = $pipes[2];
        stream_set_blocking($stdin, false);
        stream_set_blocking($stdout, false);
        stream_set_blocking($stderr, false);

        $chunks = [];
        $totalOutput = 0;
        $inputOffset = 0;
        $inputLength = strlen($input);
        $stdinOpen = true;
        $stdoutOpen = true;
        $stderrOpen = true;
        $processClosed = false;

        try {
            while ($stdoutOpen || $stderrOpen) {
                $read = [];
                if ($stdoutOpen) {
                    $read[] = $stdout;
                }
                if ($stderrOpen) {
                    $read[] = $stderr;
                }
                $write = $stdinOpen ? [$stdin] : [];
                $except = [];

                $selected = @stream_select($read, $write, $except, 5);
                if ($selected === false) {
                    throw new ReceiptUnavailable('Receipt zstd stream failed.');
                }

                if ($stdinOpen && $write !== []) {
                    if ($inputOffset >= $inputLength) {
                        fclose($stdin);
                        $stdinOpen = false;
                    } else {
                        $written = @fwrite($stdin, substr($input, $inputOffset, 65536));
                        if ($written === false) {
                            fclose($stdin);
                            $stdinOpen = false;
                        } else {
                            $inputOffset += $written;
                            if ($inputOffset >= $inputLength) {
                                fclose($stdin);
                                $stdinOpen = false;
                            }
                        }
                    }
                }

                if ($stdoutOpen && in_array($stdout, $read, true)) {
                    $limit = min(65536, max(1, $maxOutputBytes - $totalOutput + 1));
                    $outChunk = @fread($stdout, $limit);
                    if (is_string($outChunk) && $outChunk !== '') {
                        $outLen = strlen($outChunk);
                        if ($totalOutput + $outLen > $maxOutputBytes) {
                            @proc_terminate($process, 9);

                            throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
                        }
                        $totalOutput += $outLen;
                        $chunks[] = $outChunk;
                    }
                    if (feof($stdout)) {
                        fclose($stdout);
                        $stdoutOpen = false;
                    }
                }

                if ($stderrOpen && in_array($stderr, $read, true)) {
                    @fread($stderr, 8192);
                    if (feof($stderr)) {
                        fclose($stderr);
                        $stderrOpen = false;
                    }
                }
            }

            if ($stdinOpen && is_resource($stdin)) {
                @fclose($stdin);
                $stdinOpen = false;
            }

            $exitCode = proc_close($process);
            $processClosed = true;
            if ($exitCode !== 0) {
                throw new ReceiptUnavailable('Receipt zstd decompression failed.');
            }
        } finally {
            if ($stdinOpen && is_resource($stdin)) {
                @fclose($stdin);
            }
            if ($stdoutOpen && is_resource($stdout)) {
                @fclose($stdout);
            }
            if ($stderrOpen && is_resource($stderr)) {
                @fclose($stderr);
            }
            if (! $processClosed) {
                @proc_terminate($process, 9);
                @proc_close($process);
                $processClosed = true;
            }
        }

        return implode('', $chunks);
    }

    private function putS3Conditional(AwsS3V3Adapter $disk, string $key, string $payload, string $contentEncoding): void
    {
        $config = $disk->getConfig();
        $bucket = is_string($config['bucket'] ?? null) ? $config['bucket'] : '';
        if ($bucket === '') {
            throw new ReceiptUnavailable('Receipt S3 bucket is not configured.');
        }

        $stream = fopen('php://temp', 'w+b');
        if ($stream === false) {
            throw new ReceiptUnavailable('Receipt spool unavailable.');
        }

        try {
            if (fwrite($stream, $payload) !== strlen($payload) || ! rewind($stream)) {
                throw new ReceiptUnavailable('Receipt spool write failed.');
            }

            $disk->getClient()->putObject([
                'Bucket' => $bucket,
                'Key' => $disk->path($key),
                'Body' => $stream,
                'IfNoneMatch' => '*',
                'ContentType' => 'application/json',
                'ContentEncoding' => $contentEncoding,
                'Metadata' => [
                    'content_encoding' => $contentEncoding,
                    'receipt_schema_version' => '2',
                ],
            ]);
        } catch (S3Exception $exception) {
            if ($exception->getStatusCode() === 412 || $exception->getAwsErrorCode() === 'PreconditionFailed') {
                return;
            }
            throw new ReceiptUnavailable('Receipt S3 upload failed.', previous: $exception);
        } finally {
            fclose($stream);
        }
    }

    private function putLocalAtomic(Filesystem $disk, string $key, string $payload): void
    {
        $temporary = null;
        try {
            if (! $disk->makeDirectory(dirname($key))) {
                throw new ReceiptUnavailable('Receipt directory unavailable.');
            }
            /** @var FilesystemAdapter $disk */
            $path = $disk->path($key);
            if (! is_file($path)) {
                $temporary = $this->writeDurableTemp(dirname($path), '.receipt-', $payload);
                // Atomic visibility only after the complete object. A competing capture cannot overwrite.
                if (! @link($temporary, $path) && ! is_file($path)) {
                    throw new ReceiptUnavailable('Receipt immutable publish failed.');
                }
            }
            $this->syncDurablePath($disk->path(''), $path);
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    /**
     * @param  array<string, string|list<string>>  $headers
     * @return array<string, list<string>>
     */
    private static function normalizePersistedHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $rawValue) {
            $lower = strtolower(trim($name));
            if ($lower !== 'retry-after') {
                continue;
            }
            $values = is_array($rawValue) ? $rawValue : [$rawValue];
            $clean = [];
            foreach ($values as $item) {
                if ($item !== '' && strlen($item) <= 256 && preg_match('/[\r\n\x00]/', $item) !== 1) {
                    $clean[] = $item;
                }
            }
            if ($clean !== []) {
                $normalized[$lower] = $clean;
            }
        }

        return $normalized;
    }

    /** @return array<string, list<string>>|null */
    private static function extractPersistedHeaders(mixed $raw): ?array
    {
        if ($raw === null) {
            return [];
        }
        if (! is_array($raw) || $raw === []) {
            return null;
        }
        $extracted = [];
        foreach ($raw as $name => $values) {
            if (! is_string($name) || ! is_array($values) || ! array_is_list($values) || $values === []) {
                return null;
            }
            foreach ($values as $v) {
                if (! is_string($v) || $v === '' || strlen($v) > 256) {
                    return null;
                }
            }
            $extracted[$name] = $values;
        }

        return $extracted;
    }

    private function writeDurableTemp(string $directory, string $prefix, string $bytes): string
    {
        $temporary = tempnam($directory, $prefix);
        if ($temporary === false) {
            throw new ReceiptUnavailable('Receipt spool unavailable.');
        }

        try {
            $stream = fopen($temporary, 'wb');
            if ($stream === false) {
                throw new ReceiptUnavailable('Receipt spool unavailable.');
            }
            try {
                if (fwrite($stream, $bytes) !== strlen($bytes) || ! fflush($stream) || ! fsync($stream)) {
                    throw new ReceiptUnavailable('Receipt durable write unconfirmed.');
                }
            } finally {
                fclose($stream);
            }

            return $temporary;
        } catch (\Throwable $failure) {
            if (is_file($temporary)) {
                @unlink($temporary);
            }

            throw $failure;
        }
    }

    private function syncDurablePath(string $rootPath, string $filePath): void
    {
        $fileStream = @fopen($filePath, 'rb');
        if (! is_resource($fileStream)) {
            throw new ReceiptUnavailable('Receipt file durability sync unavailable.');
        }
        try {
            if (! @fsync($fileStream)) {
                throw new ReceiptUnavailable('Receipt file durability sync unconfirmed.');
            }
        } finally {
            fclose($fileStream);
        }

        $root = rtrim($rootPath, DIRECTORY_SEPARATOR);
        $directory = dirname($filePath);
        while ($root !== '' && ($directory === $root || str_starts_with($directory, $root.DIRECTORY_SEPARATOR))) {
            $dirStream = @fopen($directory, 'rb');
            if (! is_resource($dirStream)) {
                throw new ReceiptUnavailable('Receipt directory durability sync unavailable.');
            }
            try {
                if (! @fsync($dirStream)) {
                    throw new ReceiptUnavailable('Receipt directory durability sync unconfirmed.');
                }
            } finally {
                fclose($dirStream);
            }
            if ($directory === $root || dirname($directory) === $directory) {
                break;
            }
            $directory = dirname($directory);
        }
    }
}
