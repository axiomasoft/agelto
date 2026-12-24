<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Screening\ScreeningDecision;
use App\Dto\Procurement\Ai\Screening\StoredScreeningResult;
use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\DocumentRange;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Document\Prepare\ExpandedArchiveResult;
use App\Dto\Procurement\Document\Prepare\RepresentationCoverage;
use App\Dto\Procurement\Document\Prepare\UnprocessableDocumentResult;
use App\Dto\Procurement\Platform\Definition\CanonicalOrigin;
use App\Dto\Procurement\Platform\Definition\OriginBudgetPolicy;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinition;
use App\Dto\Procurement\Platform\Definition\SourceTargetDefinitions;
use App\Dto\Procurement\Process\Execution\ExecutionContext;
use App\Dto\Procurement\Process\Execution\StoreWorkData;
use App\Dto\Procurement\Process\Execution\WorkIdentity;
use App\Dto\Procurement\Process\Inputs\PrepareInput;
use App\Dto\Procurement\Process\Outcomes\StageDeferred;
use App\Dto\Procurement\Process\Outcomes\StageSucceeded;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Primitives\Duration;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\SubjectKey;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\EstimateCardinality;
use App\Enums\Procurement\Ai\ScreeningDecisionReason;
use App\Enums\Procurement\Ai\ScreeningDisposition;
use App\Enums\Procurement\Document\CoverageUnit;
use App\Enums\Procurement\Document\DocumentStatus;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Document\RetentionMode;
use App\Enums\Procurement\Document\UnprocessableReason;
use App\Enums\Procurement\Process\Core\StageCode;
use App\Enums\Procurement\Process\Core\SubjectKind;
use App\Enums\Procurement\Process\Governance\IntentState;
use App\Enums\Procurement\Process\Outcomes\DeferralReason;
use App\Exceptions\Procurement\Document\BlobIntegrityMismatchException;
use App\Models\Procurement\Ai\Analysis;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Document\DocumentVersion;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Document\BlobRetentionRepository;
use App\Repositories\Procurement\Document\DocumentRepresentationRepository;
use App\Repositories\Procurement\Document\PrepareFinalizer;
use App\Repositories\Procurement\Document\PrepareSourceRepository;
use App\Repositories\Procurement\Document\Storage\DocumentBackpressure;
use App\Repositories\Procurement\Document\StorageCapacityRepository;
use App\Repositories\Procurement\Process\Work\WorkStoreRepository;
use App\Services\Procurement\Document\PrepareHandler;
use App\Services\Procurement\Document\PreparePolicy;
use App\Services\Procurement\Document\PrepareStageCodec;
use App\Services\Procurement\Document\Retention\ArchiveMemberVerification;
use App\Services\Procurement\Document\Retention\BlobRetentionPolicy;
use App\Services\Procurement\Network\SourceCatalogSync;
use App\Services\Procurement\Prepare\Archive\MultiVolumeArchiveGroup;
use App\Services\Procurement\Prepare\Archive\MultiVolumeCompanionResult;
use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use App\Services\Procurement\Process\Execution\StageRegistry;
use App\Services\Procurement\Process\Execution\WorkFinalizer;
use App\Support\Files\PipelineTemporaryFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\FinalizeFixtures;
use Tests\Support\ProcessCore\Http\TransportFixtures;
use Tests\Support\ProcessCore\LedgerFixtures;
use Tests\Support\ProcessCore\StoredDocumentFixtures;

pest()->group('document-processing', 'document-storage-and-references');

beforeEach(function (): void {
    ExecutionFixtures::truncateLedger();
    DocumentStorageFixtures::reset();
    StoredDocumentFixtures::reset();
    $durable = DocumentStorageFixtures::domain(1073741824, 'prepare');
    $tmp = DocumentStorageFixtures::domain(2147483647, 'prepare-tmp');
    config()->set([
        'documents.disk' => 'local',
        'documents.download.disk' => 'local',
        'documents.prepare.disk' => 'local',
        'documents.prepare.temporary_disk' => 'local',
        'documents.prepare.durable_domain' => DB::table('prc_storage_domains')->where('id', $durable->value)->value('domain_key'),
        'documents.prepare.temporary_domain' => DB::table('prc_storage_domains')->where('id', $tmp->value)->value('domain_key'),
    ]);
    app()->forgetInstance(PreparePolicy::class);
    app()->forgetInstance(PrepareHandler::class);
    app()->forgetInstance(PrepareFinalizer::class);
    ExecutionFixtures::authority([StageCode::Prepare]);
    app(StageRegistry::class)->bindFinalization(StageCode::Prepare, new PrepareStageCodec, app(PrepareFinalizer::class));
});

function mvPrepVint(int $value): string
{
    $bytes = '';
    do {
        $byte = $value & 0x7F;
        $value >>= 7;
        if ($value > 0) {
            $byte |= 0x80;
        }
        $bytes .= chr($byte);
    } while ($value > 0);

    return $bytes;
}

function mvPrepRar4Header(int $type, int $flags, string $body): string
{
    $raw = pack('Cvv', $type, $flags, 7 + strlen($body)).$body;

    return pack('v', crc32($raw) & 0xFFFF).$raw;
}

function mvPrepRar4FileBlock(string $name, string $data, int $unpSize, int $extraFlags, int $dataCrc): string
{
    $body = pack('VVCVVCCvV', strlen($data), $unpSize, 3, $dataCrc & 0xFFFFFFFF, 0, 20, 0x30, strlen($name), 0100644).$name;

    return mvPrepRar4Header(0x74, 0x8000 | $extraFlags, $body).$data;
}

/** @return array{0: string, 1: string} */
function mvPrepBuildRar4TwoVolumes(string $entryName, string $payload, bool $secondHasNext = false): array
{
    $split = intdiv(strlen($payload), 2);
    $p1 = substr($payload, 0, $split);
    $p2 = substr($payload, $split);

    $part1 = "Rar!\x1a\x07\x00"
        .mvPrepRar4Header(0x73, 0x0101, pack('vV', 0, 0))
        .mvPrepRar4FileBlock($entryName, $p1, strlen($payload), 0x0002, crc32($p1))
        .mvPrepRar4Header(0x7B, 0x4001, '');

    $part2 = "Rar!\x1a\x07\x00"
        .mvPrepRar4Header(0x73, 0x0101, pack('vV', 0, 0))
        .mvPrepRar4FileBlock($entryName, $p2, strlen($payload), $secondHasNext ? 0x0003 : 0x0001, crc32($payload))
        .mvPrepRar4Header(0x7B, $secondHasNext ? 0x4001 : 0x4000, '');

    return [$part1, $part2];
}

function mvPrepRar5Block(int $type, int $flags, string $body, ?string $data = null): string
{
    if ($data !== null) {
        $flags |= 0x02;
    }
    $content = mvPrepVint($type).mvPrepVint($flags).($data !== null ? mvPrepVint(strlen($data)) : '').$body;
    $headSize = mvPrepVint(strlen($content));
    $crc = crc32($headSize.$content) & 0xFFFFFFFF;

    return pack('V', $crc).$headSize.$content.($data ?? '');
}

function mvPrepRar5FileBlock(string $name, string $data, int $unpSize, int $hflags, int $dataCrc): string
{
    $body = mvPrepVint(0x04)
        .mvPrepVint($unpSize)
        .mvPrepVint(0100644)
        .pack('V', $dataCrc & 0xFFFFFFFF)
        .mvPrepVint(0)
        .mvPrepVint(1)
        .mvPrepVint(strlen($name))
        .$name;

    return mvPrepRar5Block(2, $hflags, $body, $data);
}

/** @return array{0: string, 1: string} */
function mvPrepBuildRar5TwoVolumes(string $entryName, string $payload, bool $secondHasNext = false): array
{
    $split = intdiv(strlen($payload), 2);
    $p1 = substr($payload, 0, $split);
    $p2 = substr($payload, $split);

    $part1 = "Rar!\x1a\x07\x01\x00"
        .mvPrepRar5Block(1, 0, mvPrepVint(0x01))
        .mvPrepRar5FileBlock($entryName, $p1, strlen($payload), 0x0010, crc32($p1))
        .mvPrepRar5Block(5, 0, mvPrepVint(0x01));

    $part2 = "Rar!\x1a\x07\x01\x00"
        .mvPrepRar5Block(1, 0, mvPrepVint(0x03).mvPrepVint(1))
        .mvPrepRar5FileBlock($entryName, $p2, strlen($payload), $secondHasNext ? 0x0018 : 0x0008, crc32($payload))
        .mvPrepRar5Block(5, 0, mvPrepVint($secondHasNext ? 0x01 : 0x00));

    return [$part1, $part2];
}

/** @return array{0: string, 1: string} [z01Bytes, zipBytes] */
function mvPrepBuildSplitZip(string $entryName, string $payload): array
{
    $dir = PipelineTemporaryFile::createDirectory('mv_zip_gen_');
    try {
        file_put_contents($dir.'/'.$entryName, $payload);
        $fullZip = $dir.'/package.zip';
        $result = Process::timeout(10)->path($dir)->run(['zip', '-0', '-q', '-s', '65536', $fullZip, $entryName]);
        expect($result->successful())->toBeTrue($result->errorOutput());
        expect(is_file($dir.'/package.z01'))->toBeTrue()
            ->and(is_file($fullZip))->toBeTrue();

        return [(string) file_get_contents($dir.'/package.z01'), (string) file_get_contents($fullZip)];
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
    }
}

/** @return array{document: Document, version: DocumentVersion, blob_id: string} */
function mvPrepCreateVolumeDoc(Procurement $procurement, string $filename, string $bytes, string $mime, ?string $ext = null): array
{
    $domain = DocumentStorageFixtures::domain();
    $upload = DocumentStorageFixtures::upload($bytes, $domain);
    $doc = Document::factory()->create([
        'procurement_id' => $procurement->id,
        'platform_id' => $procurement->platform_id,
        'title' => $filename,
        'extension' => $ext ?? strtolower(pathinfo($filename, PATHINFO_EXTENSION)),
        'status' => DocumentStatus::Downloaded,
        'source_url' => null,
        'source_document_key' => 'eis:mv:'.$procurement->id.':'.$filename.':'.bin2hex(random_bytes(4)),
        'source_key_version' => 1,
        'access_schema_version' => 1,
        'access_descriptor_version' => 1,
        'reference_observed_at' => now(),
        'acquisition_cycle_seq' => 1,
        'access_descriptor' => json_encode([
            'url' => 'https://zakupki.gov.ru/44fz/filestore/public/1.0/download/priz/file.html?uid='.bin2hex(random_bytes(6)),
            'expires_at' => null,
        ], JSON_THROW_ON_ERROR),
    ]);
    DB::table('prc_procurement_documents')->insert([
        'procurement_id' => $procurement->id,
        'document_id' => $doc->id,
        'observed_at' => now(),
    ]);
    $key = ContentHash::of("document-acquisition:{$doc->id}:1");
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
        ProcessUuid::derived('document-intent:'.$key->hex),
        $key,
        StageCode::Download,
        new SubjectKey(SubjectKind::Document, $doc->id),
        ContentHash::of('document-reference:v1'),
        LedgerFixtures::hash('access'),
        1,
        1,
        IntentState::Terminal,
    ));

    $revision = DocumentStorageFixtures::observe(
        new DocumentHead($doc->id, 1, null),
        $upload,
        new SourceDocumentMetadata($filename, $mime, detectedExtension: $ext ?? strtolower(pathinfo($filename, PATHINFO_EXTENSION))),
    );
    $version = DocumentVersion::query()->findOrFail($revision->id);

    return ['document' => $doc->refresh(), 'version' => $version, 'blob_id' => $upload->reservation->id->value];
}

/** @return array{0: WorkId, 1: PrepareInput} */
function mvPrepStoreWork(Document $doc, DocumentVersion $version, ?WorkId $retryOf = null): array
{
    $policy = app(PreparePolicy::class);
    $input = new PrepareInput($version->id, $policy->hash);
    $work = new WorkId(LedgerFixtures::uuid());
    $intentId = null;
    $identity = null;
    if ($retryOf !== null) {
        $intentId = LedgerFixtures::uuid();
        $identity = new WorkIdentity($input, $intentId, $retryOf);
        DB::transaction(fn () => app(WorkStoreRepository::class)->storeIntent(
            id: $intentId,
            intentKey: $identity->key(),
            stage: StageCode::Prepare,
            subject: new SubjectKey(SubjectKind::DocumentVersion, $version->id),
            semanticPolicyHash: $policy->hash,
            accessPolicyHash: $policy->hash,
            cycleSeq: 1,
            expectedHeadGeneration: (int) DB::table('prc_documents')->where('id', $doc->id)->value('head_generation'),
            state: IntentState::Active,
        ));
    }
    DB::transaction(fn () => app(WorkStoreRepository::class)->storeWork(new StoreWorkData(
        id: $work,
        input: $input,
        inputRevision: (int) DB::table('prc_documents')->where('id', $doc->id)->value('head_generation'),
        intentId: $intentId,
        cohortKey: 'manual',
        platformId: null,
        originRunId: null,
        priority: 100,
        eventId: LedgerFixtures::uuid(),
        projectionMessageId: LedgerFixtures::uuid(),
        identity: $identity,
    )));
    ExecutionFixtures::ensureWorkScopes(StageCode::Prepare, 'manual');

    return [$work, $input];
}

function mvPrepRunPrepare(Document $doc, DocumentVersion $version, ?WorkId $retryOf = null): array
{
    [$work, $input] = mvPrepStoreWork($doc, $version, $retryOf);
    $ctx = new ExecutionContext(
        FinalizeFixtures::running($work),
        app(WorkStoreRepository::class),
        app(ProcessClock::class),
        Duration::seconds(240),
        Duration::seconds(360),
        Duration::seconds(15),
        Duration::seconds(30),
        Duration::seconds(30),
    );
    $outcome = app(PrepareHandler::class)->execute($input, $ctx);
    app(WorkFinalizer::class)->finish($ctx->lease(), $outcome);

    return [$outcome, $work];
}

test('AC-1: MultiVolumeArchiveGroup парсит partN.rar, .rar+.r00 и .zip+.z01 и сохраняет оригинальные имена', function (): void {
    $p1 = MultiVolumeArchiveGroup::parse('Смета.part1.rar');
    $p2 = MultiVolumeArchiveGroup::parse('Смета.part02.rar');
    expect($p1)->not->toBeNull()
        ->and($p1->isPrimary)->toBeTrue()
        ->and($p1->explicitMultiVolume)->toBeTrue()
        ->and($p1->volumeIndex)->toBe(1)
        ->and($p2->isPrimary)->toBeFalse()
        ->and($p2->volumeIndex)->toBe(2)
        ->and($p1->groupKey)->toBe($p2->groupKey);

    $rar = MultiVolumeArchiveGroup::parse('docs.rar');
    $r00 = MultiVolumeArchiveGroup::parse('docs.r00');
    expect($rar->isPrimary)->toBeTrue()
        ->and($rar->explicitMultiVolume)->toBeFalse()
        ->and($r00->isPrimary)->toBeFalse()
        ->and($r00->explicitMultiVolume)->toBeTrue()
        ->and($r00->volumeIndex)->toBe(2)
        ->and($rar->groupKey)->toBe($r00->groupKey);

    $zip = MultiVolumeArchiveGroup::parse('pack.zip');
    $z01 = MultiVolumeArchiveGroup::parse('pack.z01');
    expect($zip->isPrimary)->toBeTrue()
        ->and($z01->isPrimary)->toBeFalse()
        ->and($z01->volumeIndex)->toBe(1)
        ->and($zip->groupKey)->toBe($z01->groupKey);
});

test('AC-2: полные многотомные архивы (RAR4 .rar+.r00, RAR5 part1+part2, ZIP .zip+.z01) распаковываются через PrepareHandler с манифестом и статусом companion', function (string $scheme): void {
    $procurement = Procurement::factory()->create();
    $payload = str_repeat("MULTIVOLUME-{$scheme}-PAYLOAD-", $scheme === 'zip_split' ? 3000 : 12);

    if ($scheme === 'rar_part') {
        [$bytes1, $bytes2] = mvPrepBuildRar5TwoVolumes('smeta.txt', $payload);
        $primary = mvPrepCreateVolumeDoc($procurement, 'bundle.part1.rar', $bytes1, 'application/vnd.rar', 'rar');
        $companion = mvPrepCreateVolumeDoc($procurement, 'bundle.part2.rar', $bytes2, 'application/vnd.rar', 'rar');
    } elseif ($scheme === 'rar_r') {
        [$bytes1, $bytes2] = mvPrepBuildRar4TwoVolumes('smeta.txt', $payload);
        $primary = mvPrepCreateVolumeDoc($procurement, 'legacy.rar', $bytes1, 'application/vnd.rar', 'rar');
        $companion = mvPrepCreateVolumeDoc($procurement, 'legacy.r00', $bytes2, 'application/octet-stream', 'rar');
    } else {
        [$z01Bytes, $zipBytes] = mvPrepBuildSplitZip('smeta.txt', $payload);
        $primary = mvPrepCreateVolumeDoc($procurement, 'package.zip', $zipBytes, 'application/zip', 'zip');
        $companion = mvPrepCreateVolumeDoc($procurement, 'package.z01', $z01Bytes, 'application/octet-stream', 'z01');
    }

    // Companion prepare marks deduplicated_sibling with reason archive_companion
    [$compOutcome] = mvPrepRunPrepare($companion['document'], $companion['version']);
    expect($compOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($compOutcome->result)->toBeInstanceOf(MultiVolumeCompanionResult::class);
    $companionDoc = $companion['document']->refresh();
    expect($companionDoc->status)->toBe(DocumentStatus::DeduplicatedSibling)
        ->and($companionDoc->deduplicated_by_document_id)->toBe($primary['document']->id)
        ->and($companionDoc->deduplication_reason)->toBe('archive_companion')
        ->and($companionDoc->unprocessable_reason)->toBeNull();

    // Primary prepare expands complete group and records immutable manifest
    [$primaryOutcome, $primaryWork] = mvPrepRunPrepare($primary['document'], $primary['version']);
    $debugReason = $primaryOutcome instanceof StageSucceeded ? '' : json_encode([
        'class' => $primaryOutcome::class,
        'reason' => property_exists($primaryOutcome, 'reason') ? $primaryOutcome->reason->value : null,
        'doc_status' => $primary['document']->refresh()->status->value,
        'last_error' => $primary['document']->refresh()->last_error,
    ]);
    expect($primaryOutcome)->toBeInstanceOf(StageSucceeded::class, $debugReason)
        ->and($primaryOutcome->result)->toBeInstanceOf(ExpandedArchiveResult::class, $primaryOutcome->result instanceof UnprocessableDocumentResult ? $primaryOutcome->result->detail : '')
        ->and($primary['document']->refresh()->status)->toBe(DocumentStatus::Expanded);

    $child = Document::query()
        ->where('parent_document_id', $primary['document']->id)
        ->firstOrFail();
    $childVersion = DocumentVersion::query()->where('document_id', $child->id)->firstOrFail();
    expect($childVersion->parent_version_id)->toBe($primary['version']->id)
        ->and(Storage::disk($childVersion->disk)->get($childVersion->storage_path))->toBe($payload);

    $manifest = app(PrepareSourceRepository::class)->getVolumeManifest($primary['version']->id);
    expect($manifest)->not->toBeNull()
        ->and($manifest['parent_document_id'])->toBe($primary['document']->id)
        ->and($manifest['parent_version_id'])->toBe($primary['version']->id)
        ->and($manifest['volumes'])->toHaveCount(2);

    // Idempotency: re-running prepare does not duplicate child documents
    $childCountBefore = Document::query()->where('parent_document_id', $primary['document']->id)->count();
    [$repeatOutcome] = mvPrepRunPrepare($primary['document'], $primary['version'], $primaryWork);
    expect($repeatOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and(Document::query()->where('parent_document_id', $primary['document']->id)->count())->toBe($childCountBefore);
    $total = $primary['version']->size_bytes + $companion['version']->size_bytes;
    config(['documents.backpressure.quarantine_bytes' => $total]);
    $pressure = app(DocumentBackpressure::class)->snapshot();
    expect($pressure->quarantineBytes)->toBe($total)
        ->and($pressure->reason('download'))->toBe('quarantine_full');
})->with(['rar_part', 'rar_r', 'zip_split']);

test('Негатив: неполный многотомный архив откладывается на 24ч через WaitingReference и затем получает archive_incomplete', function (): void {
    $procurement = Procurement::factory()->create();
    [$bytes1, $bytes2] = mvPrepBuildRar5TwoVolumes('big.txt', str_repeat('INCOMPLETE-DATA-', 20));
    $primary = mvPrepCreateVolumeDoc($procurement, 'missing.part1.rar', $bytes1, 'application/vnd.rar', 'rar');

    // First attempt without part2 -> deferred WaitingReference
    [$outcome, $firstWork] = mvPrepRunPrepare($primary['document'], $primary['version']);
    expect($outcome)->toBeInstanceOf(StageDeferred::class)
        ->and($outcome->reason)->toBe(DeferralReason::WaitingReference);

    // Simulate 24h timeout elapsed by backdating wait deadline
    $expired = (new DateTimeImmutable)->modify('-1 hour')->format(DateTimeInterface::ATOM);
    DB::table('prc_document_version_runtime_states')
        ->where('document_version_id', $primary['version']->id)
        ->where('namespace', MultiVolumeArchiveGroup::WAIT_NAMESPACE)
        ->update(['payload' => json_encode(['group_key' => 'rar_part:missing', 'deadline_at' => $expired], JSON_THROW_ON_ERROR)]);

    [$timeoutOutcome] = mvPrepRunPrepare($primary['document'], $primary['version'], $firstWork);
    expect($timeoutOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($timeoutOutcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($timeoutOutcome->result->detail)->toContain('archive_incomplete');

    $primaryDoc = $primary['document']->refresh();
    expect($primaryDoc->status)->toBe(DocumentStatus::Unprocessable)
        ->and($primaryDoc->unprocessable_reason)->toBe(UnprocessableReason::ArchiveUnsupported)
        ->and($primaryDoc->last_error)->toContain('archive_incomplete');
});

test('Негатив: RAR5 part1+part2 с флагом ENDARC_NEXT_VOLUME (отсутствует part3) откладывается, а битый part2 сразу даёт unprocessable', function (): void {
    $procurement = Procurement::factory()->create();
    [$p1, $p2HasNext] = mvPrepBuildRar5TwoVolumes('split3.txt', str_repeat('THREE-PARTS-', 20), secondHasNext: true);
    $primary3 = mvPrepCreateVolumeDoc($procurement, 'tri.part1.rar', $p1, 'application/vnd.rar', 'rar');
    mvPrepCreateVolumeDoc($procurement, 'tri.part2.rar', $p2HasNext, 'application/vnd.rar', 'rar');

    [$deferOutcome] = mvPrepRunPrepare($primary3['document'], $primary3['version']);
    expect($deferOutcome)->toBeInstanceOf(StageDeferred::class)
        ->and($deferOutcome->reason)->toBe(DeferralReason::WaitingReference);

    // Corrupted companion volume -> immediate unprocessable without waiting 24h
    $badPrimary = mvPrepCreateVolumeDoc($procurement, 'corrupt.part1.rar', $p1, 'application/vnd.rar', 'rar');
    mvPrepCreateVolumeDoc($procurement, 'corrupt.part2.rar', 'NOT-A-VALID-RAR-VOLUME', 'application/vnd.rar', 'rar');

    [$badOutcome] = mvPrepRunPrepare($badPrimary['document'], $badPrimary['version']);
    expect($badOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($badOutcome->result)->toBeInstanceOf(UnprocessableDocumentResult::class)
        ->and($badPrimary['document']->refresh()->status)->toBe(DocumentStatus::Unprocessable);
});

test('Негатив и GC: companion защищён от удаления и ArchiveMemberVerification проверяет все тома', function (): void {
    config()->set(['documents.retention.enabled' => true, 'documents.retention.policy' => 'after_processing']);
    $procurement = Procurement::factory()->create();
    $profile = TransportFixtures::profile(['response_kind' => 'binary', 'max_text_bytes' => null, 'charset_default' => null]);
    app(SourceCatalogSync::class)->sync(new SourceTargetDefinitions('eis', [
        new SourceTargetDefinition('card', 'download', CanonicalOrigin::fromUrl('https://zakupki.gov.ru/'), [$profile], new OriginBudgetPolicy(600, 1, 2)),
    ]));

    $payload = str_repeat('RETENTION-MV-ZIP-', 5000);
    [$z01Bytes, $zipBytes] = mvPrepBuildSplitZip('protocol.pdf', $payload);
    $primary = mvPrepCreateVolumeDoc($procurement, 'ret.zip', $zipBytes, 'application/zip', 'zip');
    $companion = mvPrepCreateVolumeDoc($procurement, 'ret.z01', $z01Bytes, 'application/octet-stream', 'z01');

    mvPrepRunPrepare($companion['document'], $companion['version']);
    [$primaryOutcome] = mvPrepRunPrepare($primary['document'], $primary['version']);
    expect($primaryOutcome)->toBeInstanceOf(StageSucceeded::class)
        ->and($primaryOutcome->result)->toBeInstanceOf(ExpandedArchiveResult::class);

    $child = Document::query()->where('parent_document_id', $primary['document']->id)->firstOrFail();
    $childVersion = DocumentVersion::query()->where('document_id', $child->id)->firstOrFail();
    $domain = DocumentStorageFixtures::domain();
    $text = DocumentStorageFixtures::upload("[page:1]\nПротокол {$child->id}", $domain);
    $reprId = DB::transaction(function () use ($child, $childVersion, $text, $domain): int {
        app(StorageCapacityRepository::class)->lockDomains([$domain]);

        return app(DocumentRepresentationRepository::class)->storeLocked(
            new DocumentHead($child->id, (int) $child->refresh()->head_generation, $childVersion->id),
            $text,
            LedgerFixtures::hash('prepare'),
            RepresentationKind::Text,
            'complete',
            'fixture/1',
            'text/plain',
            new RepresentationCoverage(CoverageUnit::Page, 1, [new DocumentRange(0, 1)], []),
        );
    });
    DB::table('prc_documents')->where('id', $child->id)->update(['status' => 'prepared']);
    $run = AiFixtures::pinScreening($reprId);
    $decision = new ScreeningDecision(ScreeningDisposition::Ignore, ScreeningDecisionReason::IgnoreRule, false);
    $result = (new StoredScreeningResult(1.0, 'Протокол', EstimateCardinality::None, [], null, 1, $decision))->toArray();
    DB::table('prc_analysis_runs')->where('id', $run->id->value)->update([
        'screening_result' => json_encode($result, JSON_THROW_ON_ERROR),
        'screening_result_schema_version' => 2,
        'screening_disposition' => 'ignore',
    ]);
    Analysis::factory()->create([
        'document_version_id' => $childVersion->id,
        'analysis_run_id' => $run->id->value,
        'document_type' => 'protocol',
        'result' => $result,
        'finished_at' => now(),
    ]);

    DB::table('prc_process_work')
        ->where('document_version_id', $childVersion->id)
        ->where('stage', 'prepare')
        ->update(['state' => 'succeeded', 'reason_code' => null]);

    $repo = app(BlobRetentionRepository::class);
    $policy = new BlobRetentionPolicy(RetentionMode::AfterProcessing);

    // Companion must never be eligible for GC eviction
    expect($repo->forScreening($companion['version']->id, $policy))->toBeNull();
    $scanIds = collect($repo->scan($policy, 0))->filter()->map(fn ($c) => $c->documentId)->all();
    expect($scanIds)->not->toContain($companion['document']->id)
        ->and($scanIds)->not->toContain($primary['document']->id);

    // Child candidate passes ArchiveMemberVerification when both volumes are intact
    $childCandidate = $repo->forScreening($childVersion->id, $policy);
    expect($childCandidate)->not->toBeNull();
    expect(app(ArchiveMemberVerification::class)->verify($childCandidate))->toBeTrue();

    // Corrupting companion blob fails verification with BlobIntegrityMismatchException
    $compBlob = DB::table('prc_document_blobs')->where('id', $companion['blob_id'])->sole();
    $disk = Storage::disk($compBlob->disk);
    $corrupted = $disk->get($compBlob->object_key);
    $corrupted[0] = chr(ord($corrupted[0]) ^ 0xFF);
    $disk->put($compBlob->object_key, $corrupted);
    expect(fn () => app(ArchiveMemberVerification::class)->verify($childCandidate))
        ->toThrow(BlobIntegrityMismatchException::class);
});

test('Конкурентность: одновременное пробуждение deferred prepare для part1/part2 срабатывает ровно один раз', function (): void {
    $procurement = Procurement::factory()->create();
    [$p1, $p2] = mvPrepBuildRar5TwoVolumes('race.txt', str_repeat('RACE-TEST-', 20));
    $primary = mvPrepCreateVolumeDoc($procurement, 'race.part1.rar', $p1, 'application/vnd.rar', 'rar');
    mvPrepCreateVolumeDoc($procurement, 'race.part2.rar', $p2, 'application/vnd.rar', 'rar');

    [$work] = mvPrepStoreWork($primary['document'], $primary['version']);
    $workId = $work->value->value;

    // Place work in deferred waiting_reference state due 1 hour in the future
    DB::table('prc_process_work')->where('id', $workId)->update([
        'state' => 'deferred',
        'reason_code' => DeferralReason::WaitingReference->value,
        'due_at' => DB::raw("clock_timestamp() + interval '1 hour'"),
        'owner_token' => null,
        'lease_until' => null,
    ]);

    $workerCode = sprintf(
        <<<'PHP'
        return [
            'woken' => \Illuminate\Support\Facades\DB::update(
                "UPDATE prc_process_work
                 SET due_at = clock_timestamp(), updated_at = clock_timestamp()
                 WHERE stage = 'prepare'
                   AND document_version_id = ?
                   AND state = 'deferred'
                   AND reason_code = 'waiting_reference'
                   AND due_at > clock_timestamp()",
                [%d],
            ),
        ];
        PHP,
        $primary['version']->id,
    );

    $results = ConcurrentTransactions::concurrently([
        'w1' => $workerCode,
        'w2' => $workerCode,
    ]);

    expect(($results['w1']['woken'] ?? 0) + ($results['w2']['woken'] ?? 0))->toBe(1);
});

test('tool_supervisor.py принимает повторяемый --input-file= и сохраняет изоляцию Landlock', function (): void {
    $tools = new BoundedToolProcess;
    $dir = PipelineTemporaryFile::createDirectory('mv_sup_');
    $f1 = $dir.'/archive.part1.rar';
    $f2 = $dir.'/archive.part2.rar';
    file_put_contents($f1, 'PART1');
    file_put_contents($f2, 'PART2');
    $workDir = PipelineTemporaryFile::createDirectory('mv_sup_ws_');
    $python = 'python3';
    $supervisor = base_path('app/Services/Procurement/Prepare/Tools/tool_supervisor.py');
    $receipt = $workDir.'/receipt.json';

    try {
        $result = Process::timeout(10)->path($workDir)->run([
            $python,
            $supervisor,
            $receipt,
            '10',
            '16777216',
            '536870912',
            '10',
            "--input-file={$f1}",
            "--input-file={$f2}",
            $python,
            '-c',
            'import errno, json, sys; a=open(sys.argv[1],"rb").read().decode(); b=open(sys.argv[2],"rb").read().decode(); '
            .'tmp="allowed";'
            ."\ntry:\n open('/tmp/agelto_mv_forbidden','wb').write(b'x')\nexcept OSError as e:\n tmp=f'denied:{e.errno==errno.EACCES}'\n"
            .'print(json.dumps({"a":a,"b":b,"tmp":tmp}))',
            $f1,
            $f2,
        ]);

        expect($result->successful())->toBeTrue($result->errorOutput());
        $payload = json_decode((string) file_get_contents($receipt), true, flags: JSON_THROW_ON_ERROR);
        expect($payload['stopped'])->toBeTrue()
            ->and($payload['exit'])->toBe(0);
        $out = json_decode((string) file_get_contents($receipt.'.out'), true, flags: JSON_THROW_ON_ERROR);
        expect($out)->toBe(['a' => 'PART1', 'b' => 'PART2', 'tmp' => 'denied:True']);
    } finally {
        PipelineTemporaryFile::deleteDirectory($dir);
        PipelineTemporaryFile::deleteDirectory($workDir);
    }
});
