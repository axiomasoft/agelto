<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Download\DocumentHead;
use App\Dto\Procurement\Document\Download\SourceDocumentMetadata;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Procurement\Document\RepresentationKind;
use App\Enums\Procurement\Intelligence\Contract\PiiState;
use App\Models\Procurement\Document\Document;
use App\Models\Procurement\Procurement;
use App\Repositories\Procurement\Intelligence\Ir\DocumentIrRepository;
use App\Repositories\Procurement\Intelligence\Ir\ReplayCandidateRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrBuilder;
use App\Services\Procurement\Intelligence\Ir\DocumentIrEnvelope;
use App\Services\Procurement\Intelligence\Ir\DocumentIrStore;
use App\Services\Procurement\Intelligence\Ir\Replay\EstimateIrReplayAdapter;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayAdapter;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayCandidate;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayOutcome;
use App\Services\Procurement\Intelligence\Ir\Replay\IrReplayRegistry;
use App\Services\Procurement\Intelligence\Ir\Replay\TechSpecIrReplayAdapter;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Support\ProcessCore\DocumentStorageFixtures;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\RefreshesIntelDatabase;
use Tests\Support\WithoutTestTransaction;

uses(WithoutTestTransaction::class, RefreshesIntelDatabase::class);

beforeEach(function (): void {
    DocumentStorageFixtures::reset();
    ExecutionFixtures::truncateLedger();
    config()->set('intel.ir.enabled', true);
    config()->set('intel.ir.storage', 'inline_zstd');
    config()->set('intel.ir.zstd_level', 9);
});

/**
 * Создаёт документ с текущей версией (32-byte `BYTEA content_hash`) и опционально удаляет исходный блоб.
 *
 * @return array{document: Document, version_id: int, blob_id: string, content_sha256: string, disk: string, object_key: string}
 */
function createReplayFixtureDocument(
    ProcessUuid $domain,
    string $rawBytes,
    string $filename,
    string $mime,
    ?Procurement $procurement = null,
    bool $evictBlob = false,
): array {
    $attributes = [];
    if ($procurement !== null) {
        $attributes['procurement_id'] = $procurement->id;
        $attributes['platform_id'] = $procurement->platform_id;
    }

    $document = Document::factory()->create($attributes);
    $artifact = DocumentStorageFixtures::upload($rawBytes, $domain);
    $revision = DocumentStorageFixtures::observe(
        new DocumentHead($document->id, 1, null),
        $artifact,
        new SourceDocumentMetadata($filename, $mime),
    );

    DB::table('prc_documents')->where('id', $document->id)->update([
        'current_version_id' => $revision->id,
    ]);

    if ($evictBlob) {
        // Фиксируем полное удаление оригинала (CHECK: evicted_at IS NULL OR deletion_marked_at IS NOT NULL).
        DB::table('prc_document_blobs')->where('id', $revision->blob->id->value)->update([
            'deletion_marked_at' => now(),
            'evicted_at' => now(),
        ]);
        Storage::disk($revision->blob->disk)->delete($revision->blob->objectKey);
        Storage::disk($revision->blob->disk)->assertMissing($revision->blob->objectKey);
    }

    return [
        'document' => $document->fresh(),
        'version_id' => $revision->id,
        'blob_id' => $revision->blob->id->value,
        'content_sha256' => strtolower($revision->blob->hash->hex),
        'disk' => $revision->blob->disk,
        'object_key' => $revision->blob->objectKey,
    ];
}

/**
 * @return array<string, mixed>
 */
function runReplayCommandJson(array $parameters = []): array
{
    $exitCode = Artisan::call('intel:replay:from-ir', [...$parameters, '--json' => true]);
    $output = trim(Artisan::output());
    expect($output)->not->toBe('');

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
    $decoded['_exit_code'] = $exitCode;

    return $decoded;
}

test('AC-1: replay читает BYTEA content_hash через ReplayCandidateRepository после eviction оригинала и не ставит download-задачи', function (): void {
    $domain = DocumentStorageFixtures::domain(500000, 'ir-replay');
    $procurement = Procurement::factory()->create();
    $builder = app(DocumentIrBuilder::class);
    $store = app(DocumentIrStore::class);

    $estimateDoc = createReplayFixtureDocument(
        domain: $domain,
        rawBytes: 'binary-xlsx-estimate-payload',
        filename: 'lsr.xlsx',
        mime: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        procurement: $procurement,
        evictBlob: true,
    );
    $estimateIr = $builder->build(
        kind: RepresentationKind::TextGrid,
        content: "=== Лист: ЛСР №02-01-01 ===\n№\tНаименование\tКол-во\n1\tКабель ВВГнг\t100",
        sourceExt: 'xlsx',
        mime: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    );
    expect($store->put($estimateDoc['content_sha256'], $estimateIr, '2026-12-01'))->toBeTrue();

    $tzDoc = createReplayFixtureDocument(
        domain: $domain,
        rawBytes: 'binary-docx-tech-spec-payload',
        filename: 'tz.docx',
        mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        procurement: $procurement,
        evictBlob: true,
    );
    $tzIr = $builder->build(
        kind: RepresentationKind::Text,
        content: "1. Техническое задание на поставку насосов\nТребуется поставка в срок 30 дней.",
        sourceExt: 'docx',
        mime: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    );
    expect($store->put($tzDoc['content_sha256'], $tzIr, '2026-12-01'))->toBeTrue();

    // Подтверждаем, что оба исходных блоба полностью удалены.
    expect(DB::table('prc_document_blobs')->where('id', $estimateDoc['blob_id'])->value('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_document_blobs')->where('id', $tzDoc['blob_id'])->value('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_process_work')->count())->toBe(0);

    // 1. --scope=all
    $all = runReplayCommandJson(['--scope' => 'all', '--procurement-id' => (string) $procurement->id]);
    expect($all['_exit_code'])->toBe(0)
        ->and($all['candidates'])->toBe(2)
        ->and($all['processed'])->toBe(2)
        ->and($all['skipped_ocr_low'])->toBe(0)
        ->and($all['skipped_redacted'])->toBe(0)
        ->and($all['skipped_missing_ir'])->toBe(0)
        ->and($all['errors'])->toBe(0)
        ->and($all['by_scope']['estimates']['processed'])->toBe(1)
        ->and($all['by_scope']['tech_spec']['processed'])->toBe(1);

    // 2. --scope=estimates и --scope=tech_spec
    $onlyEstimates = runReplayCommandJson(['--scope' => 'estimates', '--procurement-id' => (string) $procurement->id]);
    expect($onlyEstimates['_exit_code'])->toBe(0)
        ->and($onlyEstimates['processed'])->toBe(1)
        ->and(array_sum(array_intersect_key($onlyEstimates['estimate_counts'], array_flip(['empty', 'unavailable', 'nonempty']))))->toBe(1)
        ->and($onlyEstimates['skipped_unmatched'])->toBe(1);

    $onlyTz = runReplayCommandJson(['--scope' => 'tech_spec', '--procurement-id' => (string) $procurement->id]);
    expect($onlyTz['_exit_code'])->toBe(0)
        ->and($onlyTz['processed'])->toBe(1)
        ->and($onlyTz['skipped_unmatched'])->toBe(1);

    // 3. Фильтры --kind-hint, --builder-version, --limit
    $byHint = runReplayCommandJson([
        '--scope' => 'all',
        '--procurement-id' => (string) $procurement->id,
        '--kind-hint' => 'estimate',
    ]);
    expect($byHint['processed'])->toBe(1)
        ->and($byHint['skipped_filtered'])->toBe(1);

    $byBuilder = runReplayCommandJson([
        '--scope' => 'all',
        '--procurement-id' => (string) $procurement->id,
        '--builder-version' => 'ir-builder/9.9',
    ]);
    expect($byBuilder['processed'])->toBe(0)
        ->and($byBuilder['skipped_filtered'])->toBe(2);

    $limited = runReplayCommandJson([
        '--scope' => 'all',
        '--procurement-id' => (string) $procurement->id,
        '--limit' => '1',
    ]);
    expect($limited['candidates'])->toBe(1)
        ->and($limited['processed'])->toBe(1);

    // Исходные блобы не тронуты, download-задачи в Process Core не созданы.
    expect(DB::table('prc_document_blobs')->where('id', $estimateDoc['blob_id'])->value('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_document_blobs')->where('id', $tzDoc['blob_id'])->value('evicted_at'))->not->toBeNull()
        ->and(DB::table('prc_process_work')->count())->toBe(0);
});

test('AC-2: ocr_low и redacted_at пропускаются без чтения байтов, missing_ir не роняет команду, --dry-run ничего не пишет', function (): void {
    $domain = DocumentStorageFixtures::domain(500000, 'ir-neg');
    $procurement = Procurement::factory()->create();
    $builder = app(DocumentIrBuilder::class);
    $store = app(DocumentIrStore::class);

    // 1. Валидный документ.
    $okDoc = createReplayFixtureDocument($domain, 'ok-doc', 'ok.txt', 'text/plain', $procurement, true);
    $okIr = $builder->build(RepresentationKind::Text, 'Техническое задание на монтаж', 'txt');
    $store->put($okDoc['content_sha256'], $okIr, '2026-12-01');

    // 2. Документ с ocr_quality = ocr_low (3).
    $lowDoc = createReplayFixtureDocument($domain, 'low-ocr-doc', 'scan.pdf', 'application/pdf', $procurement, true);
    $lowIr = $builder->build(
        kind: RepresentationKind::Text,
        content: 'Размытый скан сметы ЛСР',
        sourceExt: 'pdf',
        meta: ['ocr_quality' => 'ocr_low'],
    );
    expect($lowIr->ocrQuality)->toBe(DocumentIrEnvelope::OCR_LOW);
    $store->put($lowDoc['content_sha256'], $lowIr, '2026-12-01');

    // 3. Документ, отозванный по 152-ФЗ (redacted_at IS NOT NULL).
    $redactedDoc = createReplayFixtureDocument($domain, 'redacted-doc', 'pdn.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', $procurement, true);
    $redactedIr = $builder->build(RepresentationKind::Text, 'Техническое задание: Иванов Иван Иванович', 'docx');
    $store->put($redactedDoc['content_sha256'], $redactedIr, '2026-12-01');
    $store->redact($redactedDoc['content_sha256']);

    // 4. Документ без записи в intel_document_ir.
    $missingDoc = createReplayFixtureDocument($domain, 'missing-ir-doc', 'missing.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $procurement, true);

    // Отслеживаем SQL-запросы: проверяем, что для redacted и ocr_low не читается ir_zstd_inline/ir_ref,
    // и что при --dry-run выполняется 0 записей в pgsql и intel.
    $bodyReadsForSkipped = [];
    $writeQueries = [];
    DB::listen(static function (QueryExecuted $event) use (&$bodyReadsForSkipped, &$writeQueries, $lowDoc, $redactedDoc): void {
        $sql = strtolower($event->sql);
        if (preg_match('/^\s*(insert|update|delete|truncate|alter|create|drop)\b/', $sql) === 1) {
            $writeQueries[] = $event->connectionName.': '.$event->sql;
        }
        if (str_contains($sql, 'ir_zstd_inline') || str_contains($sql, 'ir_ref')) {
            foreach ($event->bindings as $binding) {
                if (is_string($binding) && in_array(strtolower($binding), [$lowDoc['content_sha256'], $redactedDoc['content_sha256']], true)) {
                    $bodyReadsForSkipped[] = strtolower($binding);
                }
            }
        }
    });

    $report = runReplayCommandJson([
        '--scope' => 'all',
        '--procurement-id' => (string) $procurement->id,
        '--dry-run' => true,
    ]);

    expect($report['_exit_code'])->toBe(0)
        ->and($report['dry_run'])->toBeTrue()
        ->and($report['candidates'])->toBe(4)
        ->and($report['processed'])->toBe(1)
        ->and($report['skipped_ocr_low'])->toBe(1)
        ->and($report['skipped_redacted'])->toBe(1)
        ->and($report['skipped_missing_ir'])->toBe(1)
        ->and($report['errors'])->toBe(0)
        ->and($bodyReadsForSkipped)->toBe([])
        ->and($writeQueries)->toBe([]);

    $reasonsBySha = collect($report['reasons'])->keyBy('content_sha256');
    expect($reasonsBySha[$lowDoc['content_sha256']]['status'])->toBe('skipped_ocr_low')
        ->and($reasonsBySha[$lowDoc['content_sha256']]['reason'])->toBe('ocr_low')
        ->and($reasonsBySha[$redactedDoc['content_sha256']]['status'])->toBe('skipped_redacted')
        ->and($reasonsBySha[$redactedDoc['content_sha256']]['reason'])->toBe('redacted_152fz')
        ->and($reasonsBySha[$missingDoc['content_sha256']]['status'])->toBe('skipped_missing_ir')
        ->and($reasonsBySha[$missingDoc['content_sha256']]['reason'])->toBe('missing_ir');
});

test('неизвестный --scope и некорректные числовые опции отклоняются до чтения БД', function (array $params): void {
    $queries = [];
    DB::listen(static function (QueryExecuted $event) use (&$queries): void {
        $queries[] = $event->connectionName.': '.$event->sql;
    });

    $exitCode = Artisan::call('intel:replay:from-ir', $params);
    expect($exitCode)->not->toBe(0)
        ->and($queries)->toBe([]);
})->with([
    'unknown scope' => [['--scope' => 'unknown_scope']],
    'zero limit' => [['--scope' => 'all', '--limit' => '0']],
    'negative procurement' => [['--scope' => 'estimates', '--procurement-id' => '-5']],
    'alpha limit' => [['--scope' => 'tech_spec', '--limit' => 'abc']],
]);

test('идемпотентность: повторный запуск возвращает ту же статистику, а removed_at и старые версии исключаются', function (): void {
    $domain = DocumentStorageFixtures::domain(500000, 'ir-idem');
    $procurement = Procurement::factory()->create();
    $builder = app(DocumentIrBuilder::class);
    $store = app(DocumentIrStore::class);

    // Активный документ.
    $active = createReplayFixtureDocument($domain, 'active-grid', 'estimate.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $procurement, true);
    $store->put(
        $active['content_sha256'],
        $builder->build(RepresentationKind::TextGrid, "=== Лист: ЛСР ===\n№\tНаименование\n1\tТруба", 'xlsx'),
        '2026-12-01',
    );

    // Вторая ревизия для проверки, что старая версия не читается.
    $newArtifact = DocumentStorageFixtures::upload('active-grid-v2', $domain);
    $newRev = DocumentStorageFixtures::observe(
        new DocumentHead($active['document']->id, $active['document']->head_generation, $active['version_id']),
        $newArtifact,
        new SourceDocumentMetadata('estimate-v2.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'),
    );
    DB::table('prc_documents')->where('id', $active['document']->id)->update(['current_version_id' => $newRev->id]);
    $newSha = strtolower($newRev->blob->hash->hex);
    $store->put(
        $newSha,
        $builder->build(RepresentationKind::TextGrid, "=== Лист: ЛСР v2 ===\n№\tНаименование\n1\tТруба v2", 'xlsx'),
        '2026-12-01',
    );

    // Удалённый документ (removed_at IS NOT NULL) — должен быть исключён.
    $removed = createReplayFixtureDocument($domain, 'removed-doc', 'removed.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', $procurement, true);
    DB::table('prc_documents')->where('id', $removed['document']->id)->update(['removed_at' => now()]);
    $store->put(
        $removed['content_sha256'],
        $builder->build(RepresentationKind::TextGrid, "=== Лист: Удалённый ===\n1\tПозиция", 'xlsx'),
        '2026-12-01',
    );

    // Проверяем курсор напрямую.
    $candidateRows = iterator_to_array(app(ReplayCandidateRepository::class)->cursorCandidates($procurement->id, 10));
    expect($candidateRows)->toHaveCount(1)
        ->and($candidateRows[0]->versionId)->toBe($newRev->id)
        ->and($candidateRows[0]->contentSha256)->toBe($newSha);

    $first = runReplayCommandJson(['--scope' => 'all', '--procurement-id' => (string) $procurement->id, '--limit' => '10']);
    $second = runReplayCommandJson(['--scope' => 'all', '--procurement-id' => (string) $procurement->id, '--limit' => '10']);

    expect($first)->toBe($second)
        ->and($first['_exit_code'])->toBe(0)
        ->and($first['candidates'])->toBe(1)
        ->and($first['processed'])->toBe(1)
        ->and(DB::connection('intel')->table('intel_document_ir')->count())->toBe(3)
        ->and(DB::table('prc_process_work')->count())->toBe(0);
});

test('расширяемый IrReplayRegistry регистрирует пользовательский адаптер и изолирует ошибку повреждённого IR', function (): void {
    $domain = DocumentStorageFixtures::domain(500000, 'ir-ext');
    $procurement = Procurement::factory()->create();
    $builder = app(DocumentIrBuilder::class);
    $store = app(DocumentIrStore::class);

    $good = createReplayFixtureDocument($domain, 'custom-good', 'good.txt', 'text/plain', $procurement, true);
    $store->put($good['content_sha256'], $builder->build(RepresentationKind::Text, 'Документ для кастомного адаптера', 'txt'), '2026-12-01');

    $corrupted = createReplayFixtureDocument($domain, 'custom-bad', 'bad.txt', 'text/plain', $procurement, true);
    $store->put($corrupted['content_sha256'], $builder->build(RepresentationKind::Text, 'Документ с битым IR', 'txt'), '2026-12-01');
    DB::connection('intel')->statement(
        'UPDATE intel_document_ir SET ir_zstd_inline = set_byte(ir_zstd_inline, 2, get_byte(ir_zstd_inline, 2) # 1) WHERE content_sha256 = ?',
        [$corrupted['content_sha256']],
    );

    $seenShas = [];
    $custom = new class($seenShas) implements IrReplayAdapter
    {
        /** @param list<string> $seen */
        public function __construct(private array &$seen) {}

        public function scope(): string
        {
            return 'custom_check';
        }

        public function supports(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate): bool
        {
            return $envelope->piiState !== PiiState::Unchecked;
        }

        public function replay(DocumentIrEnvelope $envelope, IrReplayCandidate $candidate, bool $dryRun): IrReplayOutcome
        {
            $this->seen[] = $candidate->contentSha256;

            return IrReplayOutcome::processed(['dry_run' => $dryRun]);
        }
    };

    $registry = (new IrReplayRegistry([new EstimateIrReplayAdapter, new TechSpecIrReplayAdapter]))->register($custom);
    app()->instance(IrReplayRegistry::class, $registry);

    $report = runReplayCommandJson(['--scope' => 'custom_check', '--procurement-id' => (string) $procurement->id]);

    expect($report['_exit_code'])->toBe(1)
        ->and($report['candidates'])->toBe(2)
        ->and($report['processed'])->toBe(1)
        ->and($report['errors'])->toBe(1)
        ->and($seenShas)->toBe([$good['content_sha256']]);

    // Восстанавливаем штатный реестр для остальных тестов и проверяем, что DocumentIrRepository не повреждён.
    app()->forgetInstance(IrReplayRegistry::class);
    expect(app(DocumentIrRepository::class)->findMetaBySha256($good['content_sha256']))->not->toBeNull();
});

test('отзыв закупки закрывает повтор до выдачи отпечатка и не затрагивает другую закупку', function (): void {
    $domain = DocumentStorageFixtures::domain(500000, 'replay-takedown');
    $procurements = Procurement::factory()->count(2)->create();
    foreach ($procurements as $procurement) {
        $document = createReplayFixtureDocument($domain, 'same content', 'plain.txt', 'text/plain', $procurement);
    }
    $ir = app(DocumentIrBuilder::class)->build(RepresentationKind::Text, 'Техническое задание', 'txt');
    app(DocumentIrStore::class)->put($document['content_sha256'], $ir);
    app(IntelTakedownRepository::class)
        ->recordTakedown($procurements[0]->id, now()->startOfMonth()->toDateString());
    $report = runReplayCommandJson(['--procurement-id' => (string) $procurements[0]->id]);
    expect($report['skipped_redacted'])->toBe(1)
        ->and(json_encode($report))->not->toContain($document['content_sha256']);
    $other = runReplayCommandJson(['--procurement-id' => (string) $procurements[1]->id]);
    expect($other['skipped_redacted'])->toBe(0)
        ->and($other['by_scope']['tech_spec']['processed'])->toBe(1);
});
