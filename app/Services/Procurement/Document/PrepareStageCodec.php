<?php

declare(strict_types=1);

namespace App\Services\Procurement\Document;

use App\Dto\Procurement\Document\Prepare\PreparedBatch;
use App\Dto\Procurement\Document\Prepare\PrepareOcrCheckpoint;
use App\Dto\Procurement\Document\Prepare\PreparePage;
use App\Dto\Procurement\Document\Prepare\PrepareRange;
use App\Dto\Procurement\Document\Storage\StorageReservationRequest;
use App\Dto\Procurement\Document\Storage\VerifiedArtifact;
use App\Dto\Procurement\Process\Outcomes\StageCheckpoint;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\VersionedPayload;
use App\Enums\Procurement\Document\PageTextStatus;
use App\Enums\Procurement\Document\StoragePhase;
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
