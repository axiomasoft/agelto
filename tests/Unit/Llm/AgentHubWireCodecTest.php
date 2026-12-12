<?php

declare(strict_types=1);

use App\Services\Procurement\ControLlm\AgentHub\AgentHubWireCodec;
use ControLlm\Application\Execution\ProviderOperationPlan;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;
use Tests\Support\ProcessCore\AgentHubFixtures;
use Tests\Support\ProcessCore\FinancialFixtures;

test('хеш запроса AgentHub совпадает с Rust для разделителей строк и буквальных escape-последовательностей', function (): void {
    $context = new PinnedLlmContext('agenthub', 'fixture-account', 'v1', 'fixture-model', 'route/1', [
        'remote_account_id' => AgentHubFixtures::ACCOUNT, 'failover_policy' => 'none',
    ], ['effort' => 'low']);
    $plan = new ProviderOperationPlan(
        new RequestIdentity(str_repeat('a', 64), str_repeat('b', 64), OperationPurpose::Generate, 0, AgentHubFixtures::JOB),
        $context, FinancialFixtures::pricing(), 'fixture',
    );
    $codec = new AgentHubWireCodec;
    $wire = $codec->compile($plan, 'https://agenthub.example', "A\u{2028}B\u{2029}C", 'Literal: \u2028 \u2029',
        (object) ['type' => 'object'], AgentHubFixtures::FILE);
    $attachments = [["A\u{2029}B.txt", 3, str_repeat('c', 64)]];

    // AgentHub's two SHA-256 digests over canonical serde_json::Value serialization.
    expect($codec->requestHash($wire, $attachments))->toBe('d7c18e00a11bfe30612d2b41b55a5cda6ab5009636599ec2875a0835a423f0ce');
});

test('AgentHubWireCodec шлёт v1.1-поля только при api_version >= 1.1', function (): void {
    $codec = new AgentHubWireCodec;
    $baseOptions = [
        'remote_account_id' => AgentHubFixtures::ACCOUNT,
        'failover_policy' => 'none',
        'agenthub_capability_packs' => ['document-analysis', 'agelto-estimates-kit'],
        'agenthub_validator_config' => ['schema_version' => 1, 'mode' => 'strict'],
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
        ->and($bodyV11['validator_config'])->toBe(['schema_version' => 1, 'mode' => 'strict']);
});
