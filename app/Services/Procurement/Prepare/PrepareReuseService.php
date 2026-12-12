<?php

declare(strict_types=1);

namespace App\Services\Procurement\Prepare;

use App\Dto\Procurement\Document\Prepare\PrepareSource;
use App\Dto\Procurement\Document\Prepare\ReusedPreparedDocument;
use App\Dto\Procurement\Prepare\Archive\ArchiveBudget;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Process\PolicyUnavailableException;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Process\Support\LedgerRow;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Prepare\Archive\ArchiveWorkspaceHelper;
use App\Services\Procurement\Prepare\Spreadsheet\SpreadsheetSheetFilter;
use App\Services\Procurement\Process\Infrastructure\PayloadReader;
use App\Settings\DocumentAcquisitionSettings;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\CanonicalJson;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Storage;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Level A cross-document content-hash reuse for prepared representations.
 *
 * Looks up an already verified complete representation matching `(source content_hash,
 * preparation_recipe_hash, range_key = 'complete', rules_hash)` in a compatible target
 * `PreparePolicy` durable storage domain & disk, and verifies `AnalysisRepresentation`
 * unit/page-proof completeness & S3 blob integrity before skipping preparation.
 */
final readonly class PrepareReuseService
{
    /** @var list<string> */
    private const array DEFAULT_SKIP_EXTENSIONS = ['sig', 'p7s', 'dwg', 'dxf', 'exe', 'dll', 'lnk'];

    /** @var list<string> */
    private const array DEFAULT_SKIP_PATTERNS = ['desktop.ini', 'Thumbs.db', '.DS_Store', '__MACOSX/*'];

    public function __construct(
        private ?EstimateParsingSettings $settings = null,
        private ?PreparePolicy $policy = null,
    ) {}

    public function isEnabled(): bool
    {
        try {
            $settings = $this->settings ?? app(EstimateParsingSettings::class);

            return $settings->enable_content_hash_reuse;
        } catch (MissingSettings) {
            return true;
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read prepare reuse policy from database.', previous: $failure);
        }
    }

    public static function computeEffectiveRulesHash(?SpreadsheetSheetFilter $sheetFilter = null): string
    {
        $skipExtensions = self::DEFAULT_SKIP_EXTENSIONS;
        $skipPatterns = self::DEFAULT_SKIP_PATTERNS;
        $acquisitionRules = [
            'prepare_max_ocr_pages' => null,
            'prepare_ocr_languages' => null,
            'prepare_artifact_max_bytes' => null,
            'prepare_quality_threshold' => null,
        ];

        try {
            $acq = app(DocumentAcquisitionSettings::class);
            $skipExtensions = $acq->skip_extensions;
            $skipPatterns = $acq->skip_filename_patterns;
            $acquisitionRules = [
                'prepare_max_ocr_pages' => $acq->prepare_max_ocr_pages,
                'prepare_ocr_languages' => $acq->prepare_ocr_languages,
                'prepare_artifact_max_bytes' => $acq->prepare_artifact_max_bytes,
                'prepare_quality_threshold' => $acq->prepare_quality_threshold,
            ];
        } catch (MissingSettings) {
        } catch (QueryException $failure) {
            throw new PolicyUnavailableException('Unable to read document acquisition policy from database.', previous: $failure);
        }

        $normExt = array_values(array_filter(array_map(
            static fn (string $ext): string => ltrim(strtolower(trim($ext)), '.'),
            $skipExtensions,
        ), static fn (string $ext): bool => $ext !== ''));
        sort($normExt, SORT_STRING);

        $normPatterns = array_values(array_filter(array_map(
            static fn (string $pattern): string => str_replace('\\', '/', trim($pattern)),
            $skipPatterns,
        ), static fn (string $pattern): bool => $pattern !== ''));
        sort($normPatterns, SORT_STRING);

        $sheetRules = ($sheetFilter ?? new SpreadsheetSheetFilter)->exportRules();

        $payload = [
            'rules_schema_version' => 1,
            'skip_extensions' => $normExt,
            'skip_filename_patterns' => $normPatterns,
            'acquisition' => $acquisitionRules,
            'excel_service_sheets' => $sheetRules,
            'ai_prepare' => [
                'xlsx_max_rows' => config('ai.prepare.xlsx_max_rows'),
                'xlsx_max_mb' => config('ai.prepare.xlsx_max_mb'),
                'xlsx_max_cells' => config('ai.prepare.xlsx_max_cells'),
                'xlsx_max_zip_entries' => config('ai.prepare.xlsx_max_zip_entries'),
                'xlsx_max_decoded_mb' => config('ai.prepare.xlsx_max_decoded_mb'),
                'xlsx_max_compression_ratio' => config('ai.prepare.xlsx_max_compression_ratio'),
                'gsfx_max_core_xml_mb' => config('ai.prepare.gsfx_max_core_xml_mb'),
            ],
            'documents' => [
                'inspection_max_bytes' => config('documents.inspection_max_bytes'),
                'signature_bytes' => config('documents.signature_bytes'),
                'tools_version' => config('documents.prepare.tools_version'),
                'languages' => config('documents.prepare.languages'),
                'quality_threshold' => config('documents.prepare.quality_threshold'),
                'allow_degraded' => config('documents.prepare.allow_degraded_representation'),
            ],
        ];

        return hash('sha256', CanonicalJson::encode($payload));
    }

    public function effectiveRulesHash(): string
    {
        return self::computeEffectiveRulesHash();
    }

    public function findReusable(
        PrepareSource $source,
        ContentHash $preparationRecipeHash,
        ?string $expectedRulesHash = null,
        ?PreparePolicy $policy = null,
    ): ?ReusedPreparedDocument {
        if (! $this->isEnabled() || $source->head->versionId === null) {
            return null;
        }

        $resolvedRulesHash = $expectedRulesHash ?? $this->effectiveRulesHash();
        if ($resolvedRulesHash === '') {
            return null;
        }

        $effectivePolicy = $policy ?? $this->policy ?? $this->resolvePolicy();
        if ($effectivePolicy === null) {
            return null;
        }

        $candidates = LedgerRow::all(
            "SELECT r.id, r.kind, r.blob_id, b.storage_domain_id, sd.domain_key,
                    encode(r.content_hash, 'hex') AS repr_hash,
                    encode(b.content_hash, 'hex') AS blob_hash,
                    r.range_key, r.tool_version, r.coverage_manifest::text AS coverage_manifest,
                    r.coverage_manifest_schema_version, r.storage_path, r.disk,
                    r.size_bytes, b.size_bytes AS blob_size_bytes,
                    r.page_count, r.token_estimate, r.mime, r.meta::text AS meta_json
             FROM prc_document_representations r
             JOIN prc_document_versions v ON v.id = r.document_version_id
             JOIN prc_document_blobs b ON b.id = r.blob_id
             JOIN prc_storage_domains sd ON sd.id = b.storage_domain_id
             WHERE v.content_hash = decode(?, 'hex')
               AND r.preparation_recipe_hash = decode(?, 'hex')
               AND r.range_key = 'complete'
               AND r.document_version_id <> ?
               AND r.coverage_manifest_schema_version = 1
               AND b.deletion_marked_at IS NULL
               AND sd.domain_key = ?
               AND b.disk = ?
               AND r.disk = b.disk
               AND r.storage_path = b.object_key
               AND r.size_bytes = b.size_bytes
               AND r.content_hash = b.content_hash
               AND r.meta->>'rules_hash' = ?
               AND NOT EXISTS (
                   SELECT 1 FROM prc_document_versions cv
                   WHERE cv.parent_version_id = v.id
               )
               AND CASE WHEN jsonb_typeof(r.coverage_manifest->'complete') = 'boolean'
                        THEN (r.coverage_manifest->>'complete')::boolean ELSE false END
             ORDER BY CASE r.kind
                 WHEN 'structured_xml' THEN 1
                 WHEN 'text_grid' THEN 2
                 WHEN 'text' THEN 3
                 ELSE 4
             END, r.id DESC
             LIMIT 5",
            [
                $source->blob->hash->hex,
                $preparationRecipeHash->hex,
                $source->head->versionId,
                $effectivePolicy->durableDomain,
                $effectivePolicy->disk,
                $resolvedRulesHash,
            ],
        );

        foreach ($candidates as $row) {
            $kind = RepresentationKind::tryFrom($row->string('kind'));
            if ($kind === null) {
                continue;
            }

            if ($row->string('domain_key') !== $effectivePolicy->durableDomain || $row->string('disk') !== $effectivePolicy->disk) {
                continue;
            }

            $coverageJson = $row->string('coverage_manifest');
            if (! self::isCoverageManifestComplete($coverageJson)) {
                continue;
            }

            $meta = $this->decodeMeta($row->string('meta_json'));
            if ($meta === null) {
                continue;
            }

            $storedRulesHash = $meta['rules_hash'] ?? null;
            if (! is_string($storedRulesHash) || $storedRulesHash === '' || ! hash_equals($resolvedRulesHash, $storedRulesHash)) {
                continue;
            }

            // Never drop embedded attachments or bypass archive depth/lineage limits when reusing GSFX containers.
            if (($meta['has_attachments'] ?? false) === true) {
                continue;
            }
            $isGsfx = ($meta['container_format'] ?? null) === 'gsfx'
                || $this->isGsfxSourceVersion($source->head->versionId);
            if ($isGsfx) {
                if (($meta['has_attachments'] ?? null) !== false) {
                    continue;
                }
                if ($this->shouldSkipGsfxForArchiveBudget($source->head->versionId)) {
                    continue;
                }
            }

            $disk = $row->string('disk');
            $storagePath = $row->string('storage_path');
            $sizeBytes = $row->int('size_bytes');
            $reprHashHex = $row->string('repr_hash');

            if (! $this->verifyBlobAndManifest($disk, $storagePath, $sizeBytes, $reprHashHex, $coverageJson, $effectivePolicy)) {
                continue;
            }

            $meta['reused_from_representation_id'] = $row->int('id');
            $meta['reused_from_source_hash'] = $source->blob->hash->hex;

            return new ReusedPreparedDocument(
                head: $source->head,
                sourceContentHash: $source->blob->hash,
                preparationRecipeHash: $preparationRecipeHash,
                sourceRepresentationId: $row->int('id'),
                kind: $kind,
                blobId: new ProcessUuid($row->string('blob_id')),
                storageDomainId: new ProcessUuid($row->string('storage_domain_id')),
                representationHash: new ContentHash($reprHashHex),
                rangeKey: $row->string('range_key'),
                toolVersion: $row->string('tool_version'),
                coverageManifestJson: $coverageJson,
                storagePath: $storagePath,
                disk: $disk,
                sizeBytes: $sizeBytes,
                pageCount: $row->nullableInt('page_count'),
                tokenEstimate: $row->nullableInt('token_estimate'),
                mime: $row->string('mime'),
                meta: $meta,
            );
        }

        return null;
    }

    public static function isCoverageManifestComplete(string $coverageJson): bool
    {
        try {
            $coverage = PayloadReader::json($coverageJson);
            if (($coverage->object->complete ?? null) !== true) {
                return false;
            }
            $unit = $coverage->string('unit');
            if (! in_array($unit, ['page', 'row', 'section'], true)) {
                return false;
            }
            if ($coverage->list('missing') !== []) {
                return false;
            }
            $sourceUnits = $coverage->integer('source_units');
            if ($sourceUnits < 1) {
                return false;
            }
            $cursor = 0;
            foreach ($coverage->list('covered') as $part) {
                if (! is_array($part) || count($part) !== 2 || ! is_int($part[0]) || ! is_int($part[1])) {
                    return false;
                }
                if ($part[0] !== $cursor || $part[1] <= $cursor) {
                    return false;
                }
                $cursor = $part[1];
            }
            if ($cursor !== $sourceUnits) {
                return false;
            }

            if (in_array($unit, ['row', 'section'], true)) {
                return true;
            }

            // Unit === 'page': enforce the exact AnalysisRepresentation::source() page-proof rules.
            if (! property_exists($coverage->object, 'pages')) {
                return false;
            }
            $proof = [];
            foreach ($coverage->list('pages') as $entry) {
                if (! $entry instanceof \stdClass
                    || ! is_int($entry->page ?? null)
                    || ! is_string($entry->status ?? null)
                    || $entry->page < 1
                    || $entry->page > $sourceUnits
                    || isset($proof[$entry->page - 1])) {
                    return false;
                }
                if (! in_array($entry->status, ['native_text', 'ocr_text', 'proved_blank'], true)) {
                    return false;
                }
                $proof[$entry->page - 1] = $entry->status;
            }

            return count($proof) === $sourceUnits;
        } catch (\Throwable) {
            return false;
        }
    }

    private function resolvePolicy(): ?PreparePolicy
    {
        try {
            return app(PreparePolicy::class);
        } catch (\Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private function decodeMeta(string $metaJson): ?array
    {
        try {
            $decoded = json_decode($metaJson, associative: true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($decoded)) {
                return null;
            }
            $result = [];
            foreach ($decoded as $key => $value) {
                if (is_string($key)) {
                    $result[$key] = $value;
                }
            }

            return $result;
        } catch (\JsonException) {
            return null;
        }
    }

    private function isGsfxSourceVersion(int $versionId): bool
    {
        $version = DocumentVersion::query()->find($versionId);
        if (! $version instanceof DocumentVersion) {
            return false;
        }
        $ext = strtolower((string) ($version->extension ?: pathinfo($version->filename, PATHINFO_EXTENSION)));

        return $ext === 'gsfx';
    }

    private function shouldSkipGsfxForArchiveBudget(int $versionId): bool
    {
        try {
            $version = DocumentVersion::query()->with('document')->find($versionId);
            if (! $version instanceof DocumentVersion || ! $version->document instanceof Document) {
                return true;
            }
            if ($version->parent_version_id !== null || (int) $version->document->archive_depth > 0) {
                return true;
            }
            $budget = ArchiveBudget::resolve();
            [$lineageDepth] = ArchiveWorkspaceHelper::lineageUsage($version);

            return max((int) $version->document->archive_depth, $lineageDepth) >= $budget->maxDepth;
        } catch (\Throwable) {
            return true;
        }
    }

    private function verifyBlobAndManifest(
        string $diskName,
        string $storagePath,
        int $expectedSizeBytes,
        string $expectedSha256,
        string $coverageJson,
        PreparePolicy $policy,
    ): bool {
        try {
            $maxBytes = PreparedArtifactPublisher::resolveArtifactMaxBytes($policy);
            if ($expectedSizeBytes < 1 || $expectedSizeBytes > $maxBytes) {
                return false;
            }
            $disk = Storage::disk($diskName);
            if (! $disk->fileExists($storagePath)) {
                return false;
            }
            if ($disk->size($storagePath) !== $expectedSizeBytes) {
                return false;
            }
            $stream = $disk->readStream($storagePath);
            if (! is_resource($stream)) {
                return false;
            }
            try {
                $bytes = '';
                while (! feof($stream)) {
                    $remaining = $maxBytes - strlen($bytes);
                    $chunk = fread($stream, max(1, min(65536, $remaining + 1)));
                    if ($chunk === false || ($chunk === '' && ! feof($stream))) {
                        return false;
                    }
                    $bytes .= $chunk;
                    if (strlen($bytes) > $maxBytes || strlen($bytes) > $expectedSizeBytes) {
                        return false;
                    }
                }
            } finally {
                fclose($stream);
            }

            if (strlen($bytes) !== $expectedSizeBytes || hash('sha256', $bytes) !== $expectedSha256) {
                return false;
            }

            (new AnalysisRepresentation($policy))->source($bytes, new ContentHash($expectedSha256), $coverageJson);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
