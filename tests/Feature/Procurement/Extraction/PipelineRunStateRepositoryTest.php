<?php

declare(strict_types=1);

use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Models\Procurement\Document\DocumentRepresentation;
use App\Models\Procurement\Document\DocumentVersion;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Execution\RequestLedger;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\ProviderOperationIds;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\CallScopeRepository;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ProcessCore\FinancialFixtures;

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

    DB::table('prc_analysis_recipes')->insertOrIgnore([
        'recipe_hash' => DB::raw("decode('{$recipeHash}', 'hex')"),
        'recipe_json' => '{}',
        'created_at' => now(),
    ]);

    DB::table('prc_analysis_runs')->insert([
        'id' => $runId,
        'document_version_id' => $version->id,
        'representation_id' => $repr->id,
        'representation_hash' => DB::raw("decode('{$reprHash}', 'hex')"),
        'recipe_hash' => DB::raw("decode('{$recipeHash}', 'hex')"),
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

    $repo->putRunState($runId, 'expired_ns', '{"old":true}', at: now()->subDays(10), ttlDays: 5);
    $repo->putRunState($runId, 'locked_ns', '{}', locked: true, at: now()->subDays(10), ttlDays: 5);
    expect($repo->runtimeBatch(now()->toImmutable(), 0, 500, false))->toBe(0)
        ->and($repo->getRunState($runId, 'expired_ns'))->not->toBeNull();

    DB::table('prc_analysis_runs')->where('id', $runId)->update([
        'publication_status' => 'published',
        'publication_digest' => DB::raw("decode('{$recipeHash}', 'hex')"),
    ]);
    expect($repo->runtimeBatch(now()->toImmutable(), 0, 1, true))->toBe(1)
        ->and($repo->getRunState($runId, 'expired_ns'))->not->toBeNull();
    $deleted = $repo->runtimeBatch(now()->toImmutable(), 0, 500, false);
    expect($repo->getRunState($runId, 'locked_ns'))->not->toBeNull();
    expect($deleted)->toBeGreaterThanOrEqual(1)
        ->and($repo->getRunState($runId, 'expired_ns'))->toBeNull()
        ->and(json_decode((string) $repo->getRunState($runId, 'extraction_context'), true))->toBe(['model' => 'test']);

    // Внешний ключ не допускает запись для несуществующего прогона.
    $unknownRunId = ProcessUuid::random()->value;
    expect(fn () => $repo->putRunState($unknownRunId, 'extraction_context', '{}'))
        ->toThrow(QueryException::class);
});

test('Очистка состояний не трогает области вызовов, отдельная очистка удаляет просроченные scope-less записи llm_call_scopes и сохраняет scoped записи', function (): void {
    $repo = app(PipelineRunStateRepository::class);
    $callScopes = app(CallScopeRepository::class);

    Provider::query()->firstOrCreate(
        ['code' => 'gemini'],
        ['driver' => 'gemini', 'transport_kind' => 'direct_api', 'is_active' => true],
    );

    $budget = app(FinancialReservationRepository::class);
    $budgetAccount = 'prune-scope-test:'.Str::uuid();
    $budget->configureAccount($budgetAccount, 'USD', 5, null, 'test', 'CallScope pruning test');
    $period = $budget->openPeriod($budgetAccount, 'USD', '2020-01-01T00:00:00Z', '2099-01-01T00:00:00Z', '999999');
    $ledger = app(RequestLedger::class);

    $makePhysicalCall = static function (string $suffix) use ($budgetAccount, $period, $ledger): string {
        $seed = (string) Str::uuid();
        $plan = new ProviderOperationPlan(
            new RequestIdentity(hash('sha256', 'prune-scope-recipe'), hash('sha256', $suffix.'-'.$seed), OperationPurpose::Generate, 0, $seed),
            new PinnedLlmContext('gemini', $budgetAccount, 'test/v1', 'gemini-4-hydrogen', 'test/v1', ['max_output_tokens' => 1024], []),
            FinancialFixtures::pricing(OperationPurpose::Generate, fixed: 1_000_000, validUntil: '2099-01-01T00:00:00Z'),
            'prune-scope:'.$seed,
        );
        $op = DB::transaction(fn () => $ledger->authorize($plan, (string) Str::uuid(), 1, $period, ProviderOperationIds::allocate()));

        return $op->physicalCallId;
    };

    $scopelessCallId = $makePhysicalCall('scopeless');
    $scopedCallId = $makePhysicalCall('scoped');
    $freshScopelessCallId = $makePhysicalCall('fresh');

    $expiredAt = now()->subDays(10);
    $repo->putCallInteraction($scopelessCallId, '{"ephemeral":"scopeless"}', at: $expiredAt, ttlDays: 5);
    $repo->putCallInteraction($scopedCallId, '{"ephemeral":"scoped"}', at: $expiredAt, ttlDays: 5);
    DB::transaction(fn () => $callScopes->recordScopeLocked($scopedCallId, 'doc_ver:999'));
    $repo->putCallInteraction($freshScopelessCallId, '{"ephemeral":"fresh"}', at: now(), ttlDays: 10);

    $repo->runtimeBatch(now()->toImmutable(), 0, 500, false);
    expect($repo->getCallInteraction($scopelessCallId))->not->toBeNull()
        ->and($repo->getCallInteraction($scopedCallId))->not->toBeNull();
    $affected = $callScopes->pruneExpired(now()->toImmutable());

    expect($affected)->toBeGreaterThanOrEqual(2)
        ->and(DB::table('llm_call_scopes')->where('physical_call_id', $scopelessCallId)->exists())->toBeFalse()
        ->and(DB::table('llm_call_scopes')->where('physical_call_id', $scopedCallId)->first())
        ->not->toBeNull()
        ->and(DB::table('llm_call_scopes')->where('physical_call_id', $scopedCallId)->value('spend_scope_key'))->toBe('doc_ver:999')
        ->and(DB::table('llm_call_scopes')->where('physical_call_id', $scopedCallId)->value('provider_state'))->toBeNull()
        ->and(DB::table('llm_call_scopes')->where('physical_call_id', $scopedCallId)->value('expires_at'))->toBeNull()
        ->and($repo->getCallInteraction($freshScopelessCallId))->toBe('{"ephemeral": "fresh"}');
});
