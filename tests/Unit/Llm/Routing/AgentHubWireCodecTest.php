<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use ControLlm\Errors\OperationDenied;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

test('хеш запроса AgentHub совпадает с Rust для разделителей строк и буквальных escape-последовательностей', function (array $options, string $expected): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
        ...$options,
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
    'без пресета' => [[], 'd7c18e00a11bfe30612d2b41b55a5cda6ab5009636599ec2875a0835a423f0ce'],
    'с пресетом' => [['agenthub_preset' => 'structured-document-extractor'], '6517b0b59c2b71ac7323c1b416580f6161ea49fe36d20d3401c65001e89e9ada'],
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
    $body = json_decode($wire->body, true, flags: JSON_THROW_ON_ERROR);

    expect($body['target']['reasoning_effort'])->toBe($effort);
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
    $bodyV10 = json_decode($codec->compile($planV10, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'])->body, true);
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
    $bodyV11 = json_decode($codec->compile($planV11, 'https://agenthub.example', 'sys', 'usr', (object) ['type' => 'object'])->body, true);
    expect($bodyV11['capability_packs'])->toBe(['document-analysis', 'agelto-estimates-kit'])
        ->and($bodyV11['validator_config'])->toBe(['mode' => 'strict', 'schema_version' => 1]);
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
