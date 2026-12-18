<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Dto\Procurement\Ai\Output\ScreeningOutputV2;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Exceptions\Procurement\Ai\NativeParseException;
use App\Repositories\Procurement\Ai\Execution\AnalysisInputRepository;
use App\Services\Procurement\Extraction\Orchestration\AnalysisRepresentation;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use App\Services\Procurement\Extraction\Tracks\Native\ArpsEstimateMapper;
use App\Services\Procurement\Extraction\Tracks\Native\GgeEstimateMapper;
use App\Services\Procurement\Extraction\Tracks\Native\GgeRowAttributes;
use App\Services\Procurement\Extraction\Tracks\Native\GsfxEstimateMapper;
use App\Services\Procurement\Extraction\Tracks\Native\NativeScreening;
use App\Settings\EstimateParsingSettings;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Schema\CanonicalSchema;
use Illuminate\Database\QueryException;
use Spatie\LaravelSettings\Exceptions\MissingSettings;

/**
 * Трек 1 выбирает преобразователь GSFX, ГГЭ или АРПС и проверяет общий контракт сметы.
 *
 * @phpstan-import-type AttachedResult from AttachedEstimateContract
 * @phpstan-import-type AttachedEstimate from AttachedEstimateContract
 * @phpstan-import-type AttachedRow from AttachedEstimateContract
 * @phpstan-import-type AttachedTotal from AttachedEstimateContract
 * @phpstan-import-type AttachedResource from AttachedEstimateContract
 * @phpstan-import-type AttachedModifier from AttachedEstimateContract
 * @phpstan-import-type AttachedPassport from AttachedEstimateContract
 *
 * @phpstan-type NativeSource array{
 *     parser_tool: string,
 *     schema_family: ?string,
 *     schema_version: ?string,
 *     output_hash: string,
 *     row_attributes?: array<string, array<string, mixed>>
 * }
 */
final readonly class NativeEstimateTrack
{
    public function __construct(
        private AnalysisRepresentation $representation,
        private AttachedEstimateContract $contract = new AttachedEstimateContract,
        private ?EstimateParsingSettings $settings = null,
        private AnalysisInputRepository $inputs = new AnalysisInputRepository,
    ) {}

    public function supports(AnalysisRunSnapshot $run): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $row = $this->inputs->kind($run->representationId);

        return $row?->string('kind') === RepresentationKind::StructuredXml->value;
    }

    /**
     * Parses & validates the native `structured_xml` representation without any LLM call
     * and returns a deterministic ScreeningOutputV2 for ScreeningFinalizer.
     *
     * @throws NativeParseException on malformed or unsupported native payloads
     */
    public function buildSyntheticScreening(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): ScreeningOutputV2
    {
        [$tool, $meta, $filename, $json] = $this->loadRepresentation($run, $context);
        $attached = $this->mapToAttachedResult($tool, $json, $meta, $filename);

        return (new NativeScreening)->build($tool, $meta, $attached['estimates'][0]);
    }

    /**
     * Parses, maps, and contract-validates the native `structured_xml` representation once ($0 LLM cost).
     *
     * @return array{
     *     attached: AttachedResult,
     *     source: NativeSource
     * }
     */
    public function buildValidatedPayload(AnalysisRunSnapshot $run, ?ExecutionContext $context = null): array
    {
        [$tool, $meta, $filename, $json] = $this->loadRepresentation($run, $context);
        $attached = $this->mapToAttachedResult($tool, $json, $meta, $filename);
        $canonicalJson = CanonicalJson::encode($attached);
        $outputHash = hash('sha256', $canonicalJson);

        /** @var NativeSource $source */
        $source = [
            'parser_tool' => $tool,
            'schema_family' => is_string($meta['schema_family'] ?? null) ? $meta['schema_family'] : null,
            'schema_version' => is_string($meta['schema_version'] ?? null) ? $meta['schema_version'] : null,
            'output_hash' => $outputHash,
        ];
        $rowAttributes = $this->extractRowAttributes($tool, $json);
        if ($rowAttributes !== []) {
            $source['row_attributes'] = $rowAttributes;
        }

        return [
            'attached' => $attached,
            'source' => $source,
        ];
    }

    /**
     * Extracts structured and raw per-row attributes (MarketAnalysis offers, supplier info,
     * VAT price variants, and unrecognized XML fields) keyed by canonical `source_location`
     * so `CanonicalEstimateDocument` persists them in `prc_estimate_items.attributes`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function extractRowAttributes(string $tool, string $json): array
    {
        return (new GgeRowAttributes)->extract($tool, $json);
    }

    /**
     * Builds validated CanonicalEstimateDocument instances directly from the prepared
     * `structured_xml` representation ($0 LLM cost).
     *
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function buildCanonicalDocuments(
        AnalysisRunSnapshot $run,
        ?int $procurementId,
        ?int $platformId,
        ?ExecutionContext $context = null,
    ): array {
        $payload = $this->buildValidatedPayload($run, $context);

        return $this->canonicalDocumentsFromPayload(
            run: $run,
            attached: $payload['attached'],
            source: $payload['source'],
            procurementId: $procurementId,
            platformId: $platformId,
        );
    }

    /**
     * @param  AttachedResult  $attached
     * @param  NativeSource  $source
     * @return non-empty-list<CanonicalEstimateDocument>
     */
    public function canonicalDocumentsFromPayload(
        AnalysisRunSnapshot $run,
        array $attached,
        array $source,
        ?int $procurementId,
        ?int $platformId,
    ): array {
        $documents = [];
        foreach ($attached['estimates'] as $estimate) {
            $documents[] = CanonicalEstimateDocument::fromNative(
                run: $run,
                estimate: $estimate,
                source: $source,
                procurement: $procurementId,
                platform: $platformId,
            );
        }

        return $documents;
    }

    /**
     * Maps raw native parser JSON (`gsfx-reader`, `gge-xml-parser`, `arps-110-parser`)
     * into the validated `AttachedResult` v2 structure using strict BCMath.
     *
     * @param  array<string, mixed>  $meta
     * @return AttachedResult
     */
    public function mapToAttachedResult(string $tool, string $json, array $meta = [], ?string $filename = null): array
    {
        if (trim($json) === '') {
            throw new NativeParseException('empty_representation', 'Structured XML representation payload is empty.');
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $failure) {
            throw new NativeParseException('invalid_native_json', 'Structured XML representation is not valid JSON.', $failure);
        }

        if (! is_array($decoded)) {
            throw new NativeParseException('invalid_native_json', 'Structured XML JSON payload must be an object.');
        }

        $payload = TrackMetadata::toStringMap($decoded);

        $estimate = match ($tool) {
            'gsfx-reader' => (new GsfxEstimateMapper)->map($payload, $filename),
            'gge-xml-parser' => (new GgeEstimateMapper)->map($payload, $meta, $filename),
            'arps-110-parser' => (new ArpsEstimateMapper)->map($payload, $filename),
            default => throw new NativeParseException('unsupported_native_tool', "Unsupported native parser tool: {$tool}."),
        };

        $result = ['estimates' => [$estimate]];

        try {
            return $this->contract->validateStructure(CanonicalJson::encode($result), $this->schema());
        } catch (\Throwable $failure) {
            throw new NativeParseException('contract_validation_failed', 'Native estimate failed canonical contract validation: '.$failure->getMessage(), $failure);
        }
    }

    /**
     * @return array{0: string, 1: array<string, mixed>, 2: ?string, 3: string}
     */
    private function loadRepresentation(AnalysisRunSnapshot $run, ?ExecutionContext $context): array
    {
        $row = $this->inputs->nativeMetadata($run->representationId);

        if ($row === null || $row->string('kind') !== RepresentationKind::StructuredXml->value) {
            throw new NativeParseException('not_structured_xml', 'Representation is not structured_xml.');
        }

        $meta = TrackMetadata::decodeJsonObject($row->nullableString('meta'));
        $tool = is_string($meta['tool'] ?? null) ? $meta['tool'] : '';
        $json = $this->representation->text(run: $run, context: $context);

        return [$tool, $meta, $row->nullableString('filename'), $json];
    }

    private function schema(): CanonicalSchema
    {
        return AttachedEstimateContract::schema();
    }

    private function isEnabled(): bool
    {
        if ($this->settings !== null) {
            return $this->settings->deterministic_native_enabled;
        }

        try {
            return app(EstimateParsingSettings::class)->deterministic_native_enabled;
        } catch (MissingSettings|QueryException) {
            return true;
        }
    }
}
