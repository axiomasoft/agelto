<?php

declare(strict_types=1);

use App\Dto\Llm\Requests\PinnedLlmContext;
use App\Dto\Llm\Requests\RequestIdentity;
use App\Enums\Llm\OperationPurpose;
use App\Services\Llm\Execution\ProviderOperationPlan;
use App\Services\Llm\Providers\AgentHubWireCodec;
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
