<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Output\PageExtractionOutputV2;
use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use App\Services\Procurement\Extraction\Orchestration\AttachedEstimateContract;
use ControLlm\Application\Execution\ProviderGenerationInput;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Application\Schema\OpenAiStrictSchemaCompiler;
use ControLlm\Application\Schema\ProviderSchemaCompiler;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\PromptSnapshot;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\AiFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;
use Tests\Support\Procurement\ExtractionFixture;
use Webmozart\Assert\Assert;

test('хеш запроса AgentHub совпадает с Rust для разделителей строк и буквальных escape-последовательностей', function (?string $preset, string $expected): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
        ...($preset === null ? [] : ['agenthub_preset' => $preset]),
    ], ['effort' => 'low']);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        $context, FinancialFixtures::pricing(), 'fixture',
    );
    $codec = new AgentHubWireCodec;
    $wire = $codec->compile($plan, 'https://agenthub.example', "A\u{2028}B\u{2029}C", 'Literal: \u2028 \u2029',
        (object) ['type' => 'object'], AgentHubFixtures::FILE);
    $attachments = [["A\u{2029}B.txt", 3, str_repeat('c', 64)]];

    // AgentHub 1.1.0, execution.rs: dialogue_body_hash + DialogueManifest::request_digest.
    expect($codec->requestHash($wire, $attachments))->toBe($expected);
})->with([
    'без пресета' => [null, 'd7c18e00a11bfe30612d2b41b55a5cda6ab5009636599ec2875a0835a423f0ce'],
    'с пресетом' => ['structured-document-extractor', '6517b0b59c2b71ac7323c1b416580f6161ea49fe36d20d3401c65001e89e9ada'],
]);

test('AgentHubWireCodec сохраняет явное усилие none отдельно от пропущенного', function (?string $effort): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
    ], $effort === null ? [] : ['effort' => $effort]);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        PinnedLlmContext::restore($context->json), FinancialFixtures::pricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object']);
    $body = CanonicalJson::decodeAssocObject($wire->body);

    expect(ExtractionFixture::field($body, 'target.reasoning_effort'))->toBe($effort);
})->with([['none'], [null]]);

test('AgentHubWireCodec шлёт v1.1-поля только при api_version >= 1.1', function (): void {
    $codec = new AgentHubWireCodec;
    $baseOptions = [
        'remote_account_id' => AgentHubFixtures::ACCOUNT,
        'failover_policy' => 'none',
        'agenthub_capability_packs' => json_encode(['document-analysis', 'agelto-estimates-kit'], JSON_THROW_ON_ERROR),
        'agenthub_validator_config' => json_encode(['schema_version' => 1, 'mode' => 'strict'], JSON_THROW_ON_ERROR),
    ];

    $planV10 = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
            ...$baseOptions,
            'agenthub_api_version' => '1.0',
        ], ['effort' => 'low']),
        FinancialFixtures::pricing(),
        'fixture',
    );
    $bodyV10 = CanonicalJson::decodeAssocObject($codec->compile($planV10, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'])->body);
    expect($bodyV10)->not->toHaveKey('capability_packs')
        ->and($bodyV10)->not->toHaveKey('validator_config');

    $planV11 = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
            ...$baseOptions,
            'agenthub_api_version' => '1.1',
        ], ['effort' => 'low']),
        FinancialFixtures::pricing(),
        'fixture',
    );
    $bodyV11 = CanonicalJson::decodeAssocObject($codec->compile($planV11, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'])->body);
    expect($bodyV11['capability_packs'] ?? null)->toBe(['document-analysis', 'agelto-estimates-kit'])
        ->and($bodyV11['validator_config'] ?? null)->toBe(['mode' => 'strict', 'schema_version' => 1]);
});

test('AgentHub не позволяет выдать исходный документ за reference с тем же идентификатором', function (): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
    ], []);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        $context, FinancialFixtures::pricing(), 'fixture',
    );
    expect(fn () => (new AgentHubWireCodec)->compile($plan, 'https://agenthub.example', 'sys', 'usr',
        (object) ['type' => 'object'], AgentHubFixtures::FILE, [['file_id' => AgentHubFixtures::FILE, 'role' => 'reference']]))
        ->toThrow(OperationDenied::class, 'invalid_agenthub_attachment');
});

test('AgentHubWireCodec выставляет priority для extraction > column_mapper > screening при поддержке job_priority', function (
    ?string $taskPurpose,
    ?string $fileId,
    ?int $expectedPriority,
): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT,
        'failover_policy' => 'none',
        'agenthub_supports_job_priority' => true,
    ], ['effort' => 'low']);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: $taskPurpose),
        $context, FinancialFixtures::pricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'], $fileId);
    $body = CanonicalJson::decodeAssocObject($wire->body);

    if ($expectedPriority === null) {
        expect($body)->not->toHaveKey('priority');
    } else {
        expect($body['priority'] ?? null)->toBe($expectedPriority);
    }
})->with([
    'attached extraction (null + file)' => [null, AgentHubFixtures::FILE, 100],
    'attached_full' => ['attached_full', AgentHubFixtures::FILE, 100],
    'repair' => ['repair', AgentHubFixtures::FILE, 100],
    'extraction:second_opinion' => ['extraction:second_opinion', AgentHubFixtures::FILE, 100],
    'rows' => ['rows', null, 100],
    'discovery' => ['discovery', null, 100],
    'column_mapper' => ['column_mapper', null, 50],
    'screening (omits 0)' => ['screening', AgentHubFixtures::FILE, null],
    'screening:second_opinion (omits 0)' => ['screening:second_opinion', null, null],
]);

test('AgentHubWireCodec применяет OpenAiStrictSchemaCompiler::strictify и включает все nullable поля строк в rows.items.required для codex', function (): void {
    $context = new PinnedLlmContext('agenthub', 'agenthub-default', 'v1', 'gpt-6.1-terra', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT,
        'remote_provider' => 'codex',
        'failover_policy' => 'none',
    ], ['effort' => 'low']);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        $context,
        FinancialFixtures::pricing(),
        'fixture',
    );

    $wire = (new AgentHubWireCodec)->compile(
        $plan,
        'https://agenthub.example',
        'sys',
        'usr',
        AttachedEstimateContract::schema()->object(),
        AgentHubFixtures::FILE,
    );
    $body = CanonicalJson::decodeAssocObject($wire->body);
    $wireSchema = Assert::isMap(data_get($body, 'response_format.json_schema.schema'));
    $rowItemSchema = Assert::isMap(data_get($wireSchema, 'properties.estimates.items.properties.rows.items'));

    expect($wireSchema)->toBeArray()
        ->and($rowItemSchema)->toBeArray()
        ->and($rowItemSchema['additionalProperties'] ?? null)->toBeFalse()
        ->and($rowItemSchema['required'] ?? [])->toContain(
            'fot_curr',
            'nr_rate_base',
            'nr_coeff',
            'nr_rate_applied',
            'nr_amount',
            'nr_table_item',
            'sp_rate_base',
            'sp_coeff',
            'sp_rate_applied',
            'sp_amount',
        );

    $propKeys = array_keys(Assert::isArray($rowItemSchema['properties'] ?? null));
    $requiredKeys = Assert::isList($rowItemSchema['required'] ?? null);
    sort($propKeys);
    sort($requiredKeys);
    expect($requiredKeys)->toBe($propKeys);

    (new OpenAiStrictSchemaCompiler)->audit($wireSchema, OpenAiStrictSchemaCompiler::GEMINI_FSM_WARN_BYTES);
});

test('AgentHub передаёт режим проверки сметы независимо от строгости диагностики', function (string $purpose, bool $slice, string $expected): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT,
        'failover_policy' => 'none',
        'agenthub_api_version' => '1.1',
        'agenthub_validator' => 'agelto_estimate_v3',
        'agenthub_validator_config' => '{"mode":"strict"}',
    ], []);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: $purpose),
        $context, FinancialFixtures::pricing(), 'fixture',
    );
    $wire = (new AgentHubWireCodec)->compile($plan, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'], AgentHubFixtures::FILE, isSlice: $slice);
    $body = CanonicalJson::decodeAssocObject($wire->body);
    expect(data_get($body, 'validator_config.mode'))->toBe('strict')
        ->and(data_get($body, 'validator_config.validation_mode', 'full'))->toBe($expected);
})->with([
    ['attached_full', false, 'full'],
    ['attached_full', true, 'slice'],
    ['repair', true, 'repair'],
    ['repair', false, 'repair'],
]);

test('AgentHub передаёт позиционный срез как текст без файла и без полного reference', function (): void {
    $context = new PinnedLlmContext('agenthub', 'fixture', 'v1', 'any', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none', 'agenthub_api_version' => '1.1',
        'agenthub_validator' => 'agelto_estimate_v3', 'attached_schema_name' => 'agelto_estimates_v1',
    ], []);
    $slice = '[pos:1] [page:0:line:12] Только нужная позиция';
    $generation = new ProviderGenerationInput(
        system: new PromptSnapshot('sys', 1), user: $slice,
        schema: (new ProviderSchemaCompiler)->compile(AiFixtures::schema(PageExtractionOutputV2::class)),
    );
    $plan = new ProviderOperationPlan(new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB, taskPurpose: 'rows'), $context, FinancialFixtures::pricing(), 'fixture', generation: $generation);
    $wire = (new AgentHubWireCodec)->compile($plan, 'https://agenthub.example', 'sys', $slice, (object) $generation->schema->definition, isSlice: true);
    $body = CanonicalJson::decodeAssocObject($wire->body);
    expect($body['attachments'])->toBe([])->and($body['messages'][1]['content'])->toBe($slice)
        ->and($body['validator_config']['validation_mode'])->toBe('slice')
        ->and($body['response_format']['json_schema']['name'])->toBe('agelto_window_v1');
});
