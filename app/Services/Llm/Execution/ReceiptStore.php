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
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Local\LocalFilesystemAdapter;

/** One bounded v1 response envelope at the pre-authorized key. No object I/O under DB locks. */
final readonly class ReceiptStore
{
    public const int MAX_BYTES = 16_777_216;

    // AgentHub terminal receipts embed the remote receipt + JSON-escaped result string (up to 16 MiB, 36 MiB transport envelope).
    private const int MAX_AGENTHUB_TERMINAL_BODY_BYTES = 37_748_736;

    // JSON can expand each body byte to a six-byte escape (for example, \u0000).
    // Keep the accepted response bound unchanged while allowing its complete v1 envelope.
    private const int MAX_ENVELOPE_BYTES = self::MAX_AGENTHUB_TERMINAL_BODY_BYTES * 6;

    public function __construct(private ReceiptPolicies $policies) {}

    /** @param array<string, string|list<string>> $headers */
    public function put(ProviderCall $call, int $status, string $body, array $headers = []): VerifiedReceipt
    {
        TransactionGuard::forbidActive('Receipt object I/O', null, 'Receipt object I/O is forbidden inside DB transactions.');
        if (! $call->claimed || $status < 100 || $status > 599 || strlen($body) > self::maxBodyBytesFor($call)) {
            throw new OperationDenied('invalid_receipt_capture');
        }
        $normalizedHeaders = self::normalizePersistedHeaders($headers);
        $envelope = [
            'version' => 1,
            'physical_call_id' => $call->authorization->physicalCallId,
            'logical_request_id' => $call->authorization->logicalRequestId,
            'request_epoch' => $call->authorization->requestEpoch,
            'send_authorization_token' => $call->authorization->sendAuthorizationToken,
            'purpose' => $call->purpose->value,
            'status' => $status,
            'body' => $body,
        ];
        if ($normalizedHeaders !== []) {
            $envelope['headers'] = $normalizedHeaders;
        }
        $bytes = CanonicalJson::encode($envelope);
        $expectedHash = hash('sha256', $bytes);
        $disk = Storage::disk($call->receiptDisk);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new ReceiptUnavailable('Receipt disk requires atomic create-if-absent support.');
        }
        $key = $call->receiptUploadKey;
        $temporary = null;
        try {
            if (! $disk->makeDirectory(dirname($key))) {
                throw new ReceiptUnavailable('Receipt directory unavailable.');
            }
            $path = $disk->path($key);
            if (! is_file($path)) {
                $temporary = $this->writeDurableTemp(dirname($path), '.receipt-', $bytes);
                // Atomic visibility only after the complete object. A competing capture cannot overwrite.
                if (! @link($temporary, $path) && ! is_file($path)) {
                    throw new ReceiptUnavailable('Receipt immutable publish failed.');
                }
            }
            $bytes = '';
            $this->syncDurablePath($disk->path(''), $path);
            $verified = $this->inspect($call) ?? throw new ReceiptUnavailable('Receipt missing after put.');
            if ($verified->hash !== $expectedHash) {
                throw new OperationDenied('immutable_receipt_conflict');
            }

            return $verified;
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
        }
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
            if ($disk->size($call->receiptUploadKey) > self::MAX_ENVELOPE_BYTES) {
                throw new ReceiptUnavailable('Receipt exceeds bounded codec.');
            }
            $bytes = $disk->get($call->receiptUploadKey);
            if (! is_string($bytes)) {
                throw new ReceiptUnavailable('Receipt read unavailable.');
            }
            if (strlen($bytes) > self::MAX_ENVELOPE_BYTES) {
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
        $hash = hash('sha256', $bytes);
        if ($call->receiptHash !== null && $call->receiptHash !== $hash) {
            throw new ReceiptUnavailable('Pinned receipt hash mismatch.');
        }
        try {
            $value = json_decode($bytes, associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($value) || ($value['version'] ?? null) !== 1
                || ($value['physical_call_id'] ?? null) !== $call->authorization->physicalCallId
                || ($value['logical_request_id'] ?? null) !== $call->authorization->logicalRequestId
                || ($value['request_epoch'] ?? null) !== $call->authorization->requestEpoch
                || ($value['send_authorization_token'] ?? null) !== $call->authorization->sendAuthorizationToken
                || ($value['purpose'] ?? null) !== $call->purpose->value || ! is_int($value['status'] ?? null) || ! is_string($value['body'] ?? null)
                || $value['status'] < 100 || $value['status'] > 599
                || strlen($value['body']) > self::maxBodyBytesFor($call) || ! $call->claimed
                || CanonicalJson::encode($value) !== $bytes) {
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
            $persistedHeaders = $headers ?? [];
            $bytes = '';

            $assessment = $call->recordedAssessment;
            if ($assessment === null) {
                $assessment = $this->policies->assess($call->context->provider, $call->purpose, $value['status'], $value['body'], $persistedHeaders);
            } elseif ($persistedHeaders !== [] && $assessment->retryAfterSeconds === null && $assessment->outcome === ReceiptOutcome::NonbillableRetry) {
                $reassessed = $this->policies->assess($call->context->provider, $call->purpose, $value['status'], $value['body'], $persistedHeaders);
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

            return new VerifiedReceipt($call, $hash, $value['status'], $value['body'], $assessment);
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

    public function verifyStorageContract(string $diskName = 'local'): void
    {
        TransactionGuard::forbidActive('Receipt object I/O', null, 'Receipt object I/O is forbidden inside DB transactions.');
        $disk = Storage::disk($diskName);
        if (! $disk->getAdapter() instanceof LocalFilesystemAdapter) {
            throw new ReceiptUnavailable('Receipt disk requires atomic create-if-absent support.');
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

    /** @param array<string, mixed> $composeConfig */
    public static function verifySharedTopology(array $composeConfig): void
    {
        $volumes = $composeConfig['volumes'] ?? null;
        if (! is_array($volumes) || (! is_array($volumes['app_storage'] ?? null) && ! array_key_exists('app_storage', $volumes))) {
            throw new ReceiptUnavailable('Receipt storage requires shared single-host app_storage volume across app, horizon and process-reconciler.');
        }
        $services = $composeConfig['services'] ?? [];
        if (! is_array($services)) {
            throw new ReceiptUnavailable('Receipt storage requires shared single-host app_storage volume across app, horizon and process-reconciler.');
        }
        foreach (['app', 'horizon', 'process-reconciler'] as $service) {
            $serviceConfig = $services[$service] ?? null;
            $serviceVolumes = is_array($serviceConfig) ? ($serviceConfig['volumes'] ?? null) : null;
            if (! is_array($serviceVolumes) || ! in_array('app_storage:/var/www/html/storage', $serviceVolumes, true)) {
                throw new ReceiptUnavailable('Receipt storage requires shared single-host app_storage volume across app, horizon and process-reconciler.');
            }
        }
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
