<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

test('PipelineRunStateRepository хранит состояние прогона с FK, TTL и очисткой просроченных записей, не трогая prc_settings', function (): void {
    $repo = app(PipelineRunStateRepository::class);
    $version = DocumentVersion::factory()->create();
    $repr = DocumentRepresentation::factory()->create(['document_version_id' => $version->id]);

    $runId = (string) Str::uuid();
    $recipeHash = hash('sha256', 'recipe-run-state');
    $reprHash = (string) DB::table('prc_document_representations')
        ->where('id', $repr->id)
        ->selectRaw("encode(content_hash, 'hex') as h")
        ->value('h');

    DB::table('prc_analysis_runs')->insert([
        'id' => $runId,
        'document_version_id' => $version->id,
        'representation_id' => $repr->id,
        'representation_hash' => DB::raw("decode('{$reprHash}', 'hex')"),
        'recipe_hash' => DB::raw("decode('{$recipeHash}', 'hex')"),
        'recipe_json' => '{}',
        'recipe_schema_version' => 1,
        'generation' => 1,
        'expected_document_head_generation' => 1,
        'expected_analysis_generation' => 1,
        'run_role' => 'default',
        'input_mode' => 'text_windows',
        'requested_reason' => 'test',
        'publication_status' => 'pending',
    ]);

    $repo->putRunState($runId, 'extraction_context', '{"model":"test"}', ttlDays: 7);
    expect(json_decode((string) $repo->getRunState($runId, 'extraction_context'), true))->toBe(['model' => 'test']);

    expect($repo->insertRunStateIfAbsent($runId, 'hybrid_excel_result', '{"ok":true}'))->toBeTrue()
        ->and($repo->insertRunStateIfAbsent($runId, 'hybrid_excel_result', '{"ok":false}'))->toBeFalse();

    $repo->putRunState($runId, 'attached_slice_result', '{"slice":2}', stateKey: 'slice:000002');
    $repo->putRunState($runId, 'attached_slice_result', '{"slice":1}', stateKey: 'slice:000001');
    expect(array_map(static fn (string $p): mixed => json_decode($p, true), $repo->listRunStatePayloads($runId, 'attached_slice_result')))->toBe([
        ['slice' => 1],
        ['slice' => 2],
    ]);

    $repo->putDocumentVersionState($version->id, 'routing_inputs', '{"tier":"triage"}', ttlDays: 1);
    expect(json_decode((string) $repo->getDocumentVersionState($version->id, 'routing_inputs'), true))->toBe(['tier' => 'triage']);

    // Ни одна строка состояния прогона не должна попадать в prc_settings.
    expect(DB::table('prc_settings')->whereIn('group', [
        'llm_run_extraction_context',
        'hybrid_excel_result',
        'llm_doc_routing_inputs',
    ])->count())->toBe(0);

    // Просроченные записи удаляются pruneExpired(), актуальные сохраняются.
    $repo->putRunState($runId, 'expired_ns', '{"old":true}', at: now()->subDays(10), ttlDays: 5);
    $deleted = $repo->pruneExpired(now());
    expect($deleted)->toBeGreaterThanOrEqual(1)
        ->and($repo->getRunState($runId, 'expired_ns'))->toBeNull()
        ->and(json_decode((string) $repo->getRunState($runId, 'extraction_context'), true))->toBe(['model' => 'test']);

    // Внешний ключ не допускает запись для несуществующего прогона.
    $unknownRunId = ProcessUuid::random()->value;
    expect(fn () => $repo->putRunState($unknownRunId, 'extraction_context', '{}'))
        ->toThrow(QueryException::class);
});
