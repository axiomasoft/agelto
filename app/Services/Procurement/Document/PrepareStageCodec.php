<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PreparedDocument;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Prepare\RestoredArchiveMember;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Outcomes\ValidatedStageResult;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\StoragePhase;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Exceptions\Procurement\Prepare\PreparePayloadLimitExceeded;
use App\Services\Procurement\Prepare\Dispatcher\StalledOcrCheckpoint;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Services\Procurement\Process\Infrastructure\StagePayloadCodec;

/** Closed schema, explicit scalar types, bounded lists. No reflection or arbitrary hydration. */
final readonly class PrepareStageCodec implements StagePayloadCodec
{
    private const int MAX_LIST_ITEMS = 10_000;

    private const int MAX_PAYLOAD_BYTES = 2_097_152;

    public function stage(): StageCode
    {
        return StageCode::Prepare;
    }

    public function initialCheckpoint(): StageCheckpoint
    {
        return new PrepareOcrCheckpoint;
    }

    public function encodeCheckpoint(StageCheckpoint $checkpoint): VersionedPayload
    {
        if ($checkpoint instanceof StalledOcrCheckpoint) {
            return $this->encode([...$this->progress($checkpoint->manifest), 'empty_partials' => $checkpoint->consecutive]);
        }
        if (! $checkpoint instanceof PrepareOcrCheckpoint) {
            throw new \InvalidArgumentException('Prepare checkpoint required.');
        }

        return $this->encode($this->progress($checkpoint));
    }

    public function decodeCheckpoint(VersionedPayload $payload): StageCheckpoint
    {
        $reader = $this->reader($payload);
        if (! property_exists($reader->object, 'empty_partials')) {
            return $this->checkpoint($reader);
        }
        $manifest = clone $reader->object;
        unset($manifest->empty_partials);

        return new StalledOcrCheckpoint($this->checkpoint(new PayloadReader($manifest)), $reader->integer('empty_partials'));
    }

    public function encodeResult(ValidatedStageResult $result): VersionedPayload
    {
        if ($result instanceof PreparedDocument) {
            self::checkListSize(count($result->expandedChildDocumentIds));

            return $this->encode([
                'head' => [$result->head->documentId, $result->head->generation, $result->head->versionId],
                'manifest' => $this->progress($result->manifest),
                'text' => $this->artifact($result->text),
                'kind' => $result->kind->value,
                'mime' => $result->mime,
                'meta' => $result->meta === [] ? new \stdClass : $result->meta,
                'coverage_unit' => $result->coverageUnit->value,
                'coverage_total' => $result->coverageTotal,
                'page_count' => $result->pageCount,
                'token_estimate' => $result->tokenEstimate,
                'tool_version' => $result->toolVersion,
                'expanded_child_document_ids' => $result->expandedChildDocumentIds,
            ]);
        }

        if ($result instanceof RestoredArchiveMember) {
            return $this->encode(['variant' => 'restored_archive_member', 'parent_version_id' => $result->parentVersionId]);
        }
        if ($result instanceof ExpandedArchiveResult) {
            self::checkListSize(count($result->expandedChildDocumentIds));

            return $this->encode([
                'variant' => 'expanded_archive',
                'head' => [$result->head->documentId, $result->head->generation, $result->head->versionId],
                'child_document_ids' => $result->expandedChildDocumentIds,
                'skipped_entries' => $result->skippedEntries,
            ]);
        }

        if ($result instanceof UnprocessableDocumentResult) {
            return $this->encode([
                'variant' => 'unprocessable',
                'head' => [$result->head->documentId, $result->head->generation, $result->head->versionId],
                'reason' => $result->reason->value,
                'detail' => $result->detail,
            ]);
        }

        if ($result instanceof ReusedPreparedDocument) {
            return $this->encode([
                'variant' => 'reused',
                'head' => [$result->head->documentId, $result->head->generation, $result->head->versionId],
                'source_content_hash' => $result->sourceContentHash->hex,
                'preparation_recipe_hash' => $result->preparationRecipeHash->hex,
                'source_representation_id' => $result->sourceRepresentationId,
                'kind' => $result->kind->value,
                'blob_id' => $result->blobId->value,
                'storage_domain_id' => $result->storageDomainId->value,
                'representation_hash' => $result->representationHash->hex,
                'range_key' => $result->rangeKey,
                'tool_version' => $result->toolVersion,
                'coverage_manifest' => $result->coverageManifestJson,
                'storage_path' => $result->storagePath,
                'disk' => $result->disk,
                'size_bytes' => $result->sizeBytes,
                'page_count' => $result->pageCount,
                'token_estimate' => $result->tokenEstimate,
                'mime' => $result->mime,
                'meta' => $result->meta === [] ? new \stdClass : $result->meta,
            ]);
        }

        throw new \InvalidArgumentException('Prepared result required.');
    }

    public function decodeResult(VersionedPayload $payload): ValidatedStageResult
    {
        $r = $this->reader($payload);
        if (property_exists($r->object, 'variant')) {
            $variant = $r->string('variant');
            if ($variant === 'restored_archive_member') {
                $r->keys(['variant', 'parent_version_id']);

                return new RestoredArchiveMember($r->integer('parent_version_id'));
            }
            if ($variant === 'expanded_archive') {
                $r->keys(['variant', 'head', 'child_document_ids', 'skipped_entries']);
                $childIds = [];
                foreach ($this->list($r, 'child_document_ids') as $id) {
                    if (! is_int($id) || $id < 1) {
                        throw new \InvalidArgumentException('Invalid expanded child document id.');
                    }
                    $childIds[] = $id;
                }

                return new ExpandedArchiveResult(
                    head: $this->readHead($r),
                    expandedChildDocumentIds: $childIds,
                    skippedEntries: $r->integer('skipped_entries'),
                );
            }
            if ($variant === 'unprocessable') {
                $r->keys(['variant', 'head', 'reason', 'detail']);

                return new UnprocessableDocumentResult(
                    head: $this->readHead($r),
                    reason: UnprocessableReason::from($r->string('reason')),
                    detail: $r->string('detail'),
                );
            }
            if ($variant === 'reused') {
                $r->keys([
                    'variant', 'head', 'source_content_hash', 'preparation_recipe_hash',
                    'source_representation_id', 'kind', 'blob_id', 'storage_domain_id',
                    'representation_hash', 'range_key', 'tool_version', 'coverage_manifest',
                    'storage_path', 'disk', 'size_bytes', 'page_count', 'token_estimate',
                    'mime', 'meta',
                ]);

                return new ReusedPreparedDocument(
                    head: $this->readHead($r),
                    sourceContentHash: new ContentHash($r->string('source_content_hash')),
                    preparationRecipeHash: new ContentHash($r->string('preparation_recipe_hash')),
                    sourceRepresentationId: $r->integer('source_representation_id'),
                    kind: RepresentationKind::from($r->string('kind')),
                    blobId: new ProcessUuid($r->string('blob_id')),
                    storageDomainId: new ProcessUuid($r->string('storage_domain_id')),
                    representationHash: new ContentHash($r->string('representation_hash')),
                    rangeKey: $r->string('range_key'),
                    toolVersion: $r->string('tool_version'),
                    coverageManifestJson: $r->string('coverage_manifest'),
                    storagePath: $r->string('storage_path'),
                    disk: $r->string('disk'),
                    sizeBytes: $r->integer('size_bytes'),
                    pageCount: $r->isNull('page_count') ? null : $r->integer('page_count'),
                    tokenEstimate: $r->isNull('token_estimate') ? null : $r->integer('token_estimate'),
                    mime: $r->string('mime'),
                    meta: $this->decodePlainObject($r->object('meta')->object),
                );
            }

            throw new \InvalidArgumentException('Unknown prepare result variant.');
        }

        if (property_exists($r->object, 'kind')) {
            $r->keys([
                'head', 'manifest', 'text', 'kind', 'mime', 'meta',
                'coverage_unit', 'coverage_total', 'page_count', 'token_estimate',
                'tool_version', 'expanded_child_document_ids',
            ]);

            $childIds = [];
            foreach ($this->list($r, 'expanded_child_document_ids') as $id) {
                if (! is_int($id) || $id < 1) {
                    throw new \InvalidArgumentException('Invalid expanded child document id.');
                }
                $childIds[] = $id;
            }

            return new PreparedDocument(
                head: $this->readHead($r),
                manifest: $this->checkpoint($r->object('manifest')),
                text: $this->readArtifact($r->object('text')),
                kind: RepresentationKind::from($r->string('kind')),
                mime: $r->string('mime'),
                meta: $this->decodePlainObject($r->object('meta')->object),
                coverageUnit: CoverageUnit::from($r->string('coverage_unit')),
                expandedChildDocumentIds: $childIds,
                coverageTotal: $r->isNull('coverage_total') ? null : $r->integer('coverage_total'),
                pageCount: $r->isNull('page_count') ? null : $r->integer('page_count'),
                tokenEstimate: $r->isNull('token_estimate') ? null : $r->integer('token_estimate'),
                toolVersion: $r->isNull('tool_version') ? null : $r->string('tool_version'),
            );
        }

        $r->keys(['head', 'manifest', 'text']);

        return new PreparedDocument($this->readHead($r), $this->checkpoint($r->object('manifest')), $this->readArtifact($r->object('text')));
    }

    /** @return array<string, mixed> */
    private function decodePlainObject(\stdClass $object, int $depth = 0): array
    {
        if ($depth > 16) {
            throw new \InvalidArgumentException('Prepared meta nesting exceeds limit.');
        }

        $result = [];
        foreach (get_object_vars($object) as $key => $value) {
            $result[(string) $key] = $this->decodePlainValue($value, $depth + 1);
        }

        return $result;
    }

    private function decodePlainValue(mixed $value, int $depth): mixed
    {
        if ($depth > 16) {
            throw new \InvalidArgumentException('Prepared meta nesting exceeds limit.');
        }
        if ($value === null || is_scalar($value)) {
            return $value;
        }
        if ($value instanceof \stdClass) {
            return $this->decodePlainObject($value, $depth);
        }
        if (is_array($value)) {
            $items = [];
            foreach ($value as $k => $v) {
                $items[$k] = $this->decodePlainValue($v, $depth + 1);
            }

            return $items;
        }

        throw new \InvalidArgumentException('Unsupported meta value.');
    }

    private function readHead(PayloadReader $r): DocumentHead
    {
        $h = $r->object->head;
        if (! is_array($h) || count($h) !== 3 || ! array_is_list($h) || ! is_int($h[0]) || ! is_int($h[1]) || ! is_int($h[2])) {
            throw new \InvalidArgumentException('Invalid document head.');
        }

        return new DocumentHead($h[0], $h[1], $h[2]);
    }

    /** @return array<string,mixed> */
    private function progress(PrepareOcrCheckpoint $c): array
    {
        self::checkListSize(count($c->pending));
        self::checkListSize(count($c->batches));

        $data = ['source' => $c->sourceHash?->hex, 'recipe' => $c->recipeHash?->hex, 'pages' => $c->originalPages, 'limit' => $c->pageLimit, 'next' => $c->nextBatchSize,
            'pending' => array_map(fn (PrepareRange $r): array => [$r->start, $r->end, $r->failures], $c->pending),
            'batches' => array_map(fn (PreparedBatch $b): array => ['artifact' => $this->artifact($b->artifact), 'pages' => $this->pages($b->pages)], $c->batches),
            'failed' => $this->pages($c->failed)];
        if ($c->archiveNextOrdinal !== null) {
            $data['archive_next_ordinal'] = $c->archiveNextOrdinal;
        }
        if ($c->archiveRulesHash !== null) {
            $data['archive_rules_hash'] = $c->archiveRulesHash->hex;
        }
        if ($c->resourceFailures > 0) {
            $data['resource_failures'] = $c->resourceFailures;
        }

        return $data;
    }

    private function checkpoint(PayloadReader $r): PrepareOcrCheckpoint
    {
        $hasArchiveOrdinal = property_exists($r->object, 'archive_next_ordinal');
        $hasArchiveRulesHash = property_exists($r->object, 'archive_rules_hash');
        $hasResourceFailures = property_exists($r->object, 'resource_failures');
        $keys = ['source', 'recipe', 'pages', 'limit', 'next', 'pending', 'batches', 'failed'];
        if ($hasArchiveOrdinal) {
            $keys[] = 'archive_next_ordinal';
        }
        if ($hasArchiveRulesHash) {
            $keys[] = 'archive_rules_hash';
        }
        if ($hasResourceFailures) {
            $keys[] = 'resource_failures';
        }
        $r->keys($keys);
        $pending = [];
        foreach ($this->list($r, 'pending') as $range) {
            if (! is_array($range) || count($range) !== 3 || ! array_is_list($range) || ! is_int($range[0]) || ! is_int($range[1]) || ! is_int($range[2])) {
                throw new \InvalidArgumentException('Invalid range.');
            }
            $pending[] = new PrepareRange($range[0], $range[1], $range[2]);
        }
        $batches = [];
        foreach ($this->list($r, 'batches') as $b) {
            if (! $b instanceof \stdClass) {
                throw new \InvalidArgumentException('Invalid batch.');
            }
            $br = new PayloadReader($b);
            $br->keys(['artifact', 'pages']);
            $pages = $this->readPages($br, 'pages');
            if ($pages === []) {
                throw new \InvalidArgumentException('Batch pages required.');
            }
            $batches[] = new PreparedBatch($this->readArtifact($br->object('artifact')), $pages);
        }

        return new PrepareOcrCheckpoint(
            $r->isNull('source') ? null : new ContentHash($r->string('source')),
            $r->isNull('recipe') ? null : new ContentHash($r->string('recipe')),
            $r->integer('pages'),
            $r->integer('limit'),
            $pending,
            $batches,
            $this->readPages($r, 'failed'),
            $r->integer('next'),
            $hasArchiveOrdinal ? $r->integer('archive_next_ordinal') : null,
            $hasArchiveRulesHash && ! $r->isNull('archive_rules_hash') ? new ContentHash($r->string('archive_rules_hash')) : null,
            $hasResourceFailures ? $r->integer('resource_failures') : 0,
        );
    }

    /**
     * @param  list<PreparePage>  $pages
     * @return list<array{int,string,?string}>
     */
    private function pages(array $pages): array
    {
        self::checkListSize(count($pages));

        return array_map(fn (PreparePage $p): array => [$p->page, $p->status->value, $p->evidence], $pages);
    }

    /** @return list<PreparePage> */
    private function readPages(PayloadReader $r, string $key): array
    {
        $result = [];
        foreach ($this->list($r, $key) as $p) {
            if (! is_array($p) || count($p) !== 3 || ! array_is_list($p) || ! is_int($p[0]) || ! is_string($p[1]) || (! is_string($p[2]) && $p[2] !== null)) {
                throw new \InvalidArgumentException('Invalid page status.');
            }
            $result[] = new PreparePage($p[0], PageTextStatus::from($p[1]), $p[2]);
        }

        return $result;
    }

    /** @return array<string,mixed> */
    private function artifact(VerifiedArtifact $a): array
    {
        $r = $a->reservation;

        return ['id' => $r->id->value, 'domain' => $r->domainId->value, 'token' => $r->ownerToken->value, 'generation' => $r->generation,
            'ceiling' => $r->byteUpperBound, 'disk' => $r->disk, 'work' => $r->workId?->value, 'attempt' => $r->attemptId?->value,
            'hash' => $a->hash->hex, 'bytes' => $a->sizeBytes];
    }

    private function readArtifact(PayloadReader $r): VerifiedArtifact
    {
        $r->keys(['id', 'domain', 'token', 'generation', 'ceiling', 'disk', 'work', 'attempt', 'hash', 'bytes']);

        return new VerifiedArtifact(new StorageReservationRequest(new ProcessUuid($r->string('id')), new ProcessUuid($r->string('domain')),
            new ProcessUuid($r->string('token')), $r->integer('generation'), $r->integer('ceiling'), StoragePhase::Prepare, $r->string('disk'),
            $r->isNull('work') ? null : new ProcessUuid($r->string('work')), $r->isNull('attempt') ? null : new ProcessUuid($r->string('attempt'))),
            new ContentHash($r->string('hash')), $r->integer('bytes'));
    }

    /** @return list<mixed> */
    private function list(PayloadReader $r, string $key): array
    {
        $v = get_object_vars($r->object)[$key] ?? null;
        if (! is_array($v) || ! array_is_list($v) || count($v) > self::MAX_LIST_ITEMS) {
            throw new \InvalidArgumentException('Invalid bounded list.');
        }

        return $v;
    }

    /** @param array<string,mixed> $d */
    private function encode(array $d): VersionedPayload
    {
        $json = json_encode($d, JSON_THROW_ON_ERROR);
        if (strlen($json) > self::MAX_PAYLOAD_BYTES) {
            throw new PreparePayloadLimitExceeded('Preparation payload exceeds byte limit.');
        }

        return new VersionedPayload($json, 1);
    }

    private static function checkListSize(int $count): void
    {
        if ($count > self::MAX_LIST_ITEMS) {
            throw new PreparePayloadLimitExceeded('Preparation list exceeds item limit.');
        }
    }

    private function reader(VersionedPayload $p): PayloadReader
    {
        if ($p->schemaVersion !== 1 || $p->json === null || strlen($p->json) > self::MAX_PAYLOAD_BYTES) {
            throw new \InvalidArgumentException('Unsupported preparation schema.');
        }

        return PayloadReader::json($p->json);
    }
}
