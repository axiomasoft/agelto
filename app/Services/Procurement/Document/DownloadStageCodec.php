<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DownloadProgress;
use App\Dto\Procurement\Document\Download\DownloadResult;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

/** Closed versioned JSON boundary; no arbitrary class hydration, unknown keys or scalar coercion. */
final readonly class DownloadStageCodec implements StagePayloadCodec
{
    public function stage(): StageCode
    {
        return StageCode::Download;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new DownloadProgress;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if (! $checkpoint instanceof DownloadProgress) {
            throw new \InvalidArgumentException('Download progress required.');
        }

        return new VersionedPayload(json_encode([
            'http_waf_failures' => $checkpoint->httpWafFailures,
            'varnish_empty_retries' => $checkpoint->varnishEmptyRetries,
            'desktop_task_id' => $checkpoint->desktopTaskId,
        ], JSON_THROW_ON_ERROR), 1);
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $d = $this->data($payload);
        if ($d === []) {
            return new DownloadProgress;
        }
        $keys = ['http_waf_failures', 'varnish_empty_retries', 'desktop_task_id'];
        if (count($d) !== count($keys) || array_diff($keys, array_keys($d)) !== []) {
            throw new \InvalidArgumentException('Unknown download progress.');
        }

        return new DownloadProgress(
            httpWafFailures: $this->integer($d['http_waf_failures']),
            varnishEmptyRetries: $this->integer($d['varnish_empty_retries']),
            desktopTaskId: $this->nullableText($d['desktop_task_id']),
        );
    }

    public function encodeResult(ValidatedStageResult $result): VersionedPayload
    {
        if (! $result instanceof DownloadResult) {
            throw new \InvalidArgumentException('Download result required.');
        }
        $r = $result->artifact->reservation;
        $payload = [
            'document' => $result->head->documentId, 'generation' => $result->head->generation, 'version' => $result->head->versionId,
            'reservation' => $r->id->value, 'domain' => $r->domainId->value, 'token' => $r->ownerToken->value,
            'owner_generation' => $r->generation, 'ceiling' => $r->byteUpperBound, 'phase' => $r->phase->value,
            'disk' => $r->disk, 'work' => $r->workId?->value, 'attempt' => $r->attemptId?->value, 'operation' => $r->operationId?->value,
            'hash' => $result->artifact->hash->hex, 'bytes' => $result->artifact->sizeBytes,
            'filename' => $result->metadata->filename, 'mime' => $result->metadata->mime, 'etag' => $result->metadata->etag,
            'last_modified' => $result->metadata->lastModified?->format(DATE_ATOM),
            'detected_extension' => $result->metadata->detectedExtension,
        ];
        if ($result->preCataloguedBlob !== null) {
            $b = $result->preCataloguedBlob;
            $payload['pre_catalogued_blob'] = [
                'id' => $b->id->value,
                'domain_id' => $b->domainId->value,
                'hash' => $b->hash->hex,
                'disk' => $b->disk,
                'object_key' => $b->objectKey,
                'size_bytes' => $b->sizeBytes,
            ];
        }

        return new VersionedPayload(json_encode($payload, JSON_THROW_ON_ERROR), 1);
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        $d = $this->data($payload);
        $required = ['document', 'generation', 'version', 'reservation', 'domain', 'token', 'owner_generation', 'ceiling', 'phase', 'disk', 'work', 'attempt', 'operation', 'hash', 'bytes', 'filename', 'mime', 'etag', 'last_modified', 'detected_extension'];
        $allowed = [...$required, 'pre_catalogued_blob'];
        if (array_diff($required, array_keys($d)) !== [] || array_diff(array_keys($d), $allowed) !== []) {
            throw new \InvalidArgumentException('Unknown download result fields.');
        }
        $modified = $this->nullableText($d['last_modified']);
        if ($modified !== null && preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/D', $modified) !== 1) {
            throw new \InvalidArgumentException('Invalid source instant.');
        }
        $preCataloguedBlob = null;
        $preCataloguedBlobValue = $d['pre_catalogued_blob'] ?? null;
        if ($preCataloguedBlobValue !== null) {
            $b = $preCataloguedBlobValue;
            $blobKeys = ['id', 'domain_id', 'hash', 'disk', 'object_key', 'size_bytes'];
            if (! is_array($b) || count($b) !== count($blobKeys) || array_diff($blobKeys, array_keys($b)) !== []) {
                throw new \InvalidArgumentException('Invalid pre_catalogued_blob fields.');
            }
            $preCataloguedBlob = new BlobReference(
                id: new ProcessUuid($this->text($b['id'])),
                domainId: new ProcessUuid($this->text($b['domain_id'])),
                hash: new ContentHash($this->text($b['hash'])),
                disk: $this->text($b['disk']),
                objectKey: $this->text($b['object_key']),
                sizeBytes: $this->integer($b['size_bytes']),
            );
        }

        return new DownloadResult(
            new DocumentHead($this->integer($d['document']), $this->integer($d['generation']), $d['version'] === null ? null : $this->integer($d['version'])),
            new VerifiedArtifact(
                new StorageReservationRequest(
                    new ProcessUuid($this->text($d['reservation'])),
                    new ProcessUuid($this->text($d['domain'])),
                    new ProcessUuid($this->text($d['token'])),
                    $this->integer($d['owner_generation']),
                    $this->integer($d['ceiling']),
                    StoragePhase::from($this->text($d['phase'])),
                    $this->text($d['disk']),
                    $this->uuid($d['work']),
                    $this->uuid($d['attempt']),
                    $this->uuid($d['operation']),
                ),
                new ContentHash($this->text($d['hash'])),
                $this->integer($d['bytes']),
            ),
            new SourceDocumentMetadata(
                $this->text($d['filename']),
                $this->text($d['mime']),
                $this->nullableText($d['etag']),
                $modified === null ? null : new \DateTimeImmutable($modified),
                detectedExtension: $this->nullableText($d['detected_extension']),
            ),
            $preCataloguedBlob,
        );
    }

    /** @return array<string,mixed> */
    private function data(VersionedPayload $p): array
    {
        if ($p->schemaVersion !== 1 || $p->json === null || strlen($p->json) > 8192 || ! str_starts_with($p->json, '{')) {
            throw new \InvalidArgumentException('Unsupported download schema.');
        }
        $d = json_decode($p->json, true, 8, JSON_THROW_ON_ERROR);
        if (! is_array($d)) {
            throw new \InvalidArgumentException('Download object required.');
        }

        $object = [];
        foreach ($d as $key => $value) {
            if (! is_string($key)) {
                throw new \InvalidArgumentException('Object fields required.');
            }
            $object[$key] = $value;
        }

        return $object;
    }

    private function integer(mixed $v): int
    {
        return is_int($v) ? $v : throw new \InvalidArgumentException('Integer required.');
    }

    private function text(mixed $v): string
    {
        return is_string($v) ? $v : throw new \InvalidArgumentException('Text required.');
    }

    private function nullableText(mixed $v): ?string
    {
        return $v === null ? null : $this->text($v);
    }

    private function uuid(mixed $v): ?ProcessUuid
    {
        return $v === null ? null : new ProcessUuid($this->text($v));
    }
}
