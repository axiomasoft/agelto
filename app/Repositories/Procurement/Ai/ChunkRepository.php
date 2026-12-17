<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai;

use App\Dto\Procurement\Ai\Extraction\ValidatedChunk;
use App\Dto\Procurement\Ai\Output\ExtractionOutput;
use App\Dto\Procurement\Ai\Output\ExtractionOutputV2;
use App\Dto\Procurement\Ai\Output\PageExtractionOutput;
use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Dto\Procurement\Ai\Planning\AnalysisWindowSnapshot;
use App\Dto\Procurement\Ai\Planning\ChunkReference;
use App\Dto\Procurement\Ai\Planning\PageRange;
use App\Dto\Procurement\Ai\Planning\PositionRange;
use App\Dto\Procurement\Ai\Planning\RowRange;
use App\Dto\Procurement\Document\Storage\BlobReference;
use App\Dto\Procurement\Process\Outcomes\ArtifactRef;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Process\Outcomes\BlockedReason;
use App\Exceptions\Procurement\Document\ArtifactUnavailable;
use App\Exceptions\Procurement\Process\PublicationBlocked;
use App\Repositories\Procurement\Document\ArtifactRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Extraction\Pipeline\AnalysisRangeCodec;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\StructuredResult;
use ControLlm\Domain\Enums\StructuredDisposition;
use Illuminate\Support\Facades\DB;

/** Only the future guarded checkpoint/finalizer owner may call this in its transaction. */
final class ChunkRepository
{
    public function __construct(private readonly ArtifactRepository $artifacts) {}

    /**
     * Restore the exact accepted reference inventory; partition policy checks its count after the range walk.
     *
     * @param  list<ChunkReference>  $references
     * @return array{ranges: list<RowRange|PageRange|PositionRange>, storedChunkCount: int|null}
     */
    public function acceptedCoverage(AnalysisWindowSnapshot $window, array $references): array
    {
        $ranges = [];
        $seen = [];
        foreach ($references as $reference) {
            if (isset($seen[$reference->id->value])) {
                throw new \InvalidArgumentException('Duplicate accepted chunk reference.');
            }
            $seen[$reference->id->value] = true;
            $ranges[] = $this->acceptedRange(window: $window, reference: $reference);
        }
        $stored = LedgerRow::one('SELECT count(*) AS count FROM prc_analysis_chunks WHERE window_id=?', [$window->id->value]);
        if ($stored?->int('count') === 2 && count($references) === 1) {
            $effective = $this->forWindow($window);
            if (count($effective) === 1 && $effective[0]->id == $references[0]->id && $effective[0]->outputHash == $references[0]->outputHash) {
                return ['ranges' => $ranges, 'storedChunkCount' => 1];
            }
        }

        return ['ranges' => $ranges, 'storedChunkCount' => $stored?->int('count')];
    }

    /**
     * Restore and fully revalidate immutable canonical rows, without object-store I/O.
     *
     * @return list<ValidatedChunk>
     */
    public function forWindow(AnalysisWindowSnapshot $window): array
    {
        $rows = LedgerRow::all("SELECT *,encode(output_hash,'hex') AS output_hex,encode(subrange_key,'hex') AS subrange_hex FROM prc_analysis_chunks
            WHERE window_id=? AND run_id=? AND recipe_hash=decode(?,'hex') ORDER BY subrange_key,output_ordinal LIMIT 4097",
            [$window->id->value, $window->run->id->value, $window->run->recipe->hash->hex]);
        if (count($rows) > 4096) {
            throw new PublicationBlocked(BlockedReason::ExtractionIncomplete);
        }
        $chunks = [];
        foreach ($rows as $row) {
            if ($row->int('canonical_rows_schema_version') !== 1 || $row->int('provenance_schema_version') !== 1 || $row->int('output_ref_schema_version') !== 1) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $provenance = PayloadReader::json($row->string('provenance'));
            $range = $provenance->object('range');
            $ref = PayloadReader::json($row->string('output_ref'));
            try {
                $decodedRows = json_decode($row->string('canonical_rows'), true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($decodedRows)) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $isV2 = array_key_exists('estimate_number', $decodedRows) || array_key_exists('passport', $decodedRows);
                $outputClass = match (true) {
                    $window->run->source !== null && $isV2 => PageExtractionOutputV2::class,
                    $window->run->source !== null => PageExtractionOutput::class,
                    $isV2 => ExtractionOutputV2::class,
                    default => ExtractionOutput::class,
                };
                $projection = property_exists($provenance->object, 'projected_from') ? AnalysisRangeCodec::restore($provenance->object('projected_from')) : null;
                if ($projection !== null && ! $projection instanceof PositionRange) {
                    throw new PublicationBlocked(BlockedReason::ChunkConflict);
                }
                $chunk = new ValidatedChunk(new ProcessUuid($row->string('id')), $window, AnalysisRangeCodec::restore($range),
                    $row->int('output_ordinal'), new ArtifactRef($ref->string('disk'), $ref->string('key'), new ContentHash($ref->string('sha256'))),
                    new StructuredResult(StructuredDisposition::Accepted, $outputClass::from($decodedRows)), $projection);
            } catch (\InvalidArgumentException) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            if ($chunk->outputHash->hex !== $row->string('output_hex') || $chunk->subrangeKey->hex !== $row->string('subrange_hex')
                || $provenance->string('representation_hash') !== $window->run->representationHash->hex || $provenance->string('input_hash') !== $window->inputHash->hex) {
                throw new PublicationBlocked(BlockedReason::ChunkConflict);
            }
            $chunks[] = $chunk;
        }

        // Preserve ordinal zero as immutable evidence. A successfully reverified
        // repair is a second physical row, exposed as one effective source range.
        if (count($chunks) === 2 && $chunks[0]->outputOrdinal === 0 && $chunks[1]->outputOrdinal === 1
            && $chunks[0]->range == $window->range && $chunks[1]->range == $window->range
            && LedgerRow::one("SELECT 1 FROM prc_analysis_run_states WHERE analysis_run_id=? AND namespace='assembled_repair_v1'
                AND locked AND payload->>'fragment'=?", [$window->run->id->value, 'window:'.$window->id->value]) !== null) {
            $revision = $chunks[1];
            $decoded = CanonicalJson::decodeAssocObject($revision->canonicalRows);
            $v2 = array_key_exists('estimate_number', $decoded) || array_key_exists('passport', $decoded);
            $type = $window->run->source !== null
                ? ($v2 ? PageExtractionOutputV2::class : PageExtractionOutput::class)
                : ($v2 ? ExtractionOutputV2::class : ExtractionOutput::class);

            return [new ValidatedChunk($revision->id, $window, $revision->range, 0, $revision->outputRef,
                new StructuredResult(StructuredDisposition::Accepted, $type::from($decoded)))];
        }

        return $chunks;
    }

    /** Duplicate delivery returns the original durable reference, even with a different proposed ID. */
    public function storeLocked(ValidatedChunk $chunk): ChunkReference
    {
        CallerTransaction::require('Validated analysis chunk');
        $window = $chunk->window;
        $stored = LedgerRow::one("SELECT encode(input_hash,'hex') AS hash FROM prc_analysis_windows WHERE id=? AND run_id=? AND window_key=?", [
            $window->id->value, $window->run->id->value, $window->windowKey,
        ]);
        if ($stored?->string('hash') !== $window->inputHash->hex) {
            throw new \InvalidArgumentException('Analysis window input drift.');
        }
        $blob = LedgerRow::one("SELECT *,encode(content_hash,'hex') AS hash FROM prc_document_blobs WHERE disk=? AND object_key=? AND content_hash=decode(?,'hex')",
            [$chunk->outputRef->disk, $chunk->outputRef->key, $chunk->outputRef->sha256->hex]);
        if ($blob === null) {
            throw new ArtifactUnavailable('Validated chunk requires a verified accounted object.');
        }
        $this->artifacts->referenceLocked(new BlobReference(new ProcessUuid($blob->string('id')), new ProcessUuid($blob->string('storage_domain_id')),
            new ContentHash($blob->string('hash')), $blob->string('disk'), $blob->string('object_key'), $blob->int('size_bytes')));
        DB::affectingStatement("INSERT INTO prc_analysis_chunks(id,run_id,window_id,window_key,recipe_hash,subrange_key,output_ordinal,
            output_ref,output_ref_schema_version,output_hash,canonical_rows,canonical_rows_schema_version,provenance,provenance_schema_version,completed_at)
            VALUES (?,?,?,?,decode(?,'hex'),decode(?,'hex'),?,?::jsonb,1,decode(?,'hex'),?::jsonb,1,?::jsonb,1,clock_timestamp())
            ON CONFLICT(run_id,window_key,recipe_hash,subrange_key,output_ordinal) DO NOTHING", [
            $chunk->id->value, $window->run->id->value, $window->id->value, $window->windowKey, $window->run->recipe->hash->hex,
            $chunk->subrangeKey->hex, $chunk->outputOrdinal, CanonicalJson::encode(['disk' => $chunk->outputRef->disk, 'key' => $chunk->outputRef->key, 'sha256' => $chunk->outputRef->sha256->hex]),
            $chunk->outputHash->hex, $chunk->canonicalRows, CanonicalJson::encode(['input_hash' => $window->inputHash->hex,
                'representation_hash' => $window->run->representationHash->hex, 'range' => $chunk->range->fields(), ...($chunk->projectedFrom === null ? [] : ['projected_from' => $chunk->projectedFrom->fields()])]),
        ]);
        $existing = LedgerRow::one("SELECT id,encode(output_hash,'hex') AS hash FROM prc_analysis_chunks WHERE run_id=? AND window_key=? AND recipe_hash=decode(?,'hex') AND subrange_key=decode(?,'hex') AND output_ordinal=?", [
            $window->run->id->value, $window->windowKey, $window->run->recipe->hash->hex, $chunk->subrangeKey->hex, $chunk->outputOrdinal,
        ]);
        if ($existing?->string('hash') !== $chunk->outputHash->hex) {
            throw new PublicationBlocked(BlockedReason::ChunkConflict);
        }

        return new ChunkReference(new ProcessUuid($existing->string('id')), new ContentHash($existing->string('hash')));
    }

    private function acceptedRange(AnalysisWindowSnapshot $window, ChunkReference $reference): RowRange|PageRange|PositionRange
    {
        $row = LedgerRow::one(
            "SELECT provenance::text AS provenance,encode(output_hash,'hex') AS hash FROM prc_analysis_chunks
             WHERE id=? AND window_id=? AND recipe_hash=decode(?,'hex')",
            [$reference->id->value, $window->id->value, $window->run->recipe->hash->hex],
        );
        if ($row === null || $row->string('hash') !== $reference->outputHash->hex) {
            throw new \InvalidArgumentException('Accepted chunk identity/hash mismatch.');
        }

        return AnalysisRangeCodec::restore(PayloadReader::json($row->string('provenance'))->object('range'));
    }
}
