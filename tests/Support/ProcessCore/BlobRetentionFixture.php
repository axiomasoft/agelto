<?php

declare(strict_types=1);

namespace Tests\Support\ProcessCore;

use App\Dto\Procurement\Ai\Execution\AnalysisRunSnapshot;
use App\Dto\Procurement\Ai\Planning\PositionManifest;
use App\Dto\Procurement\Ai\Planning\PositionManifestEntry;
use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Storage\DocumentRevision;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\PartitionCoverage;
use App\Services\Procurement\Network\SourceCatalogSync;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\Http\TransportFixtures;

final readonly class BlobRetentionFixture
{
    public Document $document;

    public DocumentRevision $version;

    public AnalysisRunSnapshot $run;

    public string $original;

    public function __construct(string $scenario = 'ignore', ?string $body = null, ?Carbon $finished = null, string $summary = 'Протокол', bool $reversible = false, bool $sameDomain = false, ?Procurement $procurement = null, string $host = 'zakupki.gov.ru')
    {
        $default = $procurement === null;
        $procurement ??= Procurement::factory()->create();
        $code = DB::table('prc_platforms')->where('id', $procurement->platform_id)->soleValue('code');
        if ($default) {
            expect($code)->toBe('eis');
        }
        $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
        app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions($code, [
            new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl('https://'.$host.'/'), [$profile], new OriginBudgetPolicy(600, 1, 2)),
        ]));
        $this->document = Document::factory()->create([
            'procurement_id' => $procurement->id, 'platform_id' => $procurement->platform_id,
            'source_url' => null, 'source_document_key' => $code.':document:'.$procurement->id,
            'source_key_version' => 1, 'access_schema_version' => 1, 'access_descriptor_version' => 1,
            'reference_observed_at' => now(), 'acquisition_cycle_seq' => 1,
            'access_descriptor' => json_encode([
                'url' => 'https://'.$host.'/44fz/filestore/public/1.0/download/priz/file.html?uid='.$procurement->id,
                'expires_at' => null,
            ], JSON_THROW_ON_ERROR),
        ]);
        $id = $this->document->id;
        DB::table('prc_procurement_documents')->insert(['procurement_id' => $procurement->id, 'document_id' => $id, 'observed_at' => now()]);
        $key = ContentHash::of("document-acquisition:{$id}:1");
        DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
            ProcessUuid::derived('document-intent:'.$key->hex), $key, StageCode::Download,
            new SubjectKey(SubjectKind::Document, $id), ContentHash::of('document-reference:v1'), LedgerFixtures::hash('access'),
            1, 1, IntentState::Terminal,
        ));

        $domain = DocumentStorageFixtures::domain();
        $this->original = $reversible ? (string) $body : '%PDF-retention-'.$id;
        $this->version = DocumentStorageFixtures::observe(new DocumentHead($id, 1, null), DocumentStorageFixtures::upload($this->original, $domain),
            $reversible ? new SourceDocumentMetadata('fixture.txt', 'text/plain') : null);
        if (in_array($scenario, ['unprocessable', 'expanded'], true)) {
            DB::table('prc_documents')->where('id', $id)->update([
                'status' => $scenario, 'updated_at' => $finished ?? now(),
            ]);

            return;
        }
        if (! $sameDomain && ($reversible || $scenario === 'published')) {
            $domain = DocumentStorageFixtures::domain(prefix: 'representation');
        }
        $text = DocumentStorageFixtures::upload($body ?? "[page:1]\nПротокол {$id}", $domain);
        $representationId = DB::transaction(function () use ($domain, $text, $reversible, $scenario): int {
            app(StorageCapacityRepository::class)->lockDomains([$domain]);

            return app(DocumentRepresentationRepository::class)->storeLocked(
                $this->version->head, $text, LedgerFixtures::hash('prepare'), RepresentationKind::Text,
                'complete', 'fixture/1', 'text/plain', new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
                ($reversible || $scenario === 'published') ? ['position_manifest' => (new PositionManifest($text->hash->hex, 'exact', [
                    new PositionManifestEntry(0, 'page:1', 1, 2, 2, '1', null, false, false),
                ]))->fields()] : [],
            );
        });
        DB::table('prc_documents')->where('id', $id)->update(['status' => 'prepared']);
        $this->run = AiFixtures::pinScreening($representationId);
        $disposition = $scenario === 'published' ? 'extract' : (in_array($scenario, ['review', 'extract', 'retain'], true) ? $scenario : 'ignore');
        $decision = new ScreeningDecision(ScreeningDisposition::from($disposition), match ($disposition) {
            'retain' => ScreeningDecisionReason::KnownTypeNoAnalyzer,
            'extract' => ScreeningDecisionReason::AnalyzerAvailable,
            'review' => ScreeningDecisionReason::LowConfidence,
            default => ScreeningDecisionReason::IgnoreRule,
        }, $disposition === 'extract');
        $result = (new StoredScreeningResult(1.0, $summary, EstimateCardinality::None, [], null, 1, $decision))->toArray();
        DB::table('prc_analysis_runs')->where('id', $this->run->id->value)->update([
            'screening_result' => json_encode(match ($scenario) {
                'published' => ['document_type' => 'estimate', 'estimate_cardinality' => 'single', 'is_estimate_candidate' => true],
                'v1' => ['document_type' => 'protocol', 'estimate_cardinality' => 'none'],
                'candidate', 'canonical', 'conflict' => [
                    'document_type' => $scenario === 'conflict' ? 'tech_spec' : 'protocol',
                    'estimate_cardinality' => 'none', 'is_estimate_candidate' => $scenario === 'candidate',
                ],
                default => $result,
            }, JSON_THROW_ON_ERROR),
            'screening_result_schema_version' => $scenario === 'v1' ? 1 : 2, 'screening_disposition' => $disposition,
        ]);
        Analysis::factory()->create([
            'document_version_id' => $this->version->id, 'analysis_run_id' => $this->run->id->value,
            'document_type' => match ($scenario) {
                'estimate_type', 'published' => 'estimate',
                'unknown' => 'unknown',
                'null_type' => null,
                default => 'protocol',
            },
            'result' => $result, 'finished_at' => $scenario === 'unfinished' ? null : ($finished ?? now()),
            'superseded_at' => $scenario === 'superseded' ? now() : null,
        ]);
    }

    public function durable(): int
    {
        return (int) DB::table('prc_storage_domains')->where('id', $this->version->blob->domainId->value)->value('accounted_durable_bytes');
    }

    public function assertRetained(): void
    {
        $blob = $this->version->blob;
        expect(Storage::disk($blob->disk)->get($blob->objectKey))->toBe($this->original);
        $row = DB::table('prc_document_blobs')->where('id', $blob->id->value)->sole();
        expect($row->deletion_marked_at)->toBeNull()->and($row->evicted_at)->toBeNull();
    }

    public function event(string $status, Carbon $at, string $field = 'status'): void
    {
        app(PartitionCoverage::class)->ensureMonths('prc_events', [$at]);
        DB::table('prc_events')->insert([
            'procurement_id' => $this->document->procurement_id, 'event_type' => 'status_changed',
            'field' => $field, 'new_value' => $status, 'occurred_at' => $at->toIso8601String(),
        ]);
    }
}
