<?php

declare(strict_types=1);

use App\Services\Procurement\Discovery\Execution\CallBudget;
use App\Services\Procurement\Discovery\Execution\CallResolution;
use App\Services\Procurement\Discovery\Execution\FixtureTransport;
use App\Services\Procurement\Discovery\Execution\MissingReceipt;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Work;

it('covers standalone submit, poll, terminal reads, commit and clock skew', function (): void {
    config(['outbound.standalone_operation.max_deadline_seconds' => 420,
        'llm.agenthub.connections.default.request_timeout_seconds' => 60,
        'discovery.result_retention_seconds' => 86400]);
    $budget = CallBudget::configured(true);
    expect($budget->lease)->toBeGreaterThanOrEqual(420 + 420 + 3 * 95 + 20 + 10)
        ->and($budget->resolution)->toBe(86400 - 30);
    config(['discovery.lease_seconds' => 1155]);
    expect(CallBudget::configured(true)->lease)->toBe(1155);
    config(['outbound.standalone_operation.max_deadline_seconds' => 421]);
    expect(fn () => CallBudget::configured(true))->toThrow(DomainException::class, 'invalid_discovery_lease');
    config(['discovery.lease_seconds' => 120]);
    expect(fn () => CallBudget::configured(false))->toThrow(DomainException::class, 'invalid_discovery_lease');
});

it('requires a guaranteed live receipt window without preventing fixture recovery', function (): void {
    config(['discovery.result_retention_seconds' => 0]);
    expect(fn () => CallBudget::configured(true))->toThrow(DomainException::class, 'result_retention_required')
        ->and(CallBudget::configured(false)->resolution)->toBeGreaterThan(420);
});

it('never infers lost from elapsed time, missing local evidence or a legacy call', function (): void {
    foreach ([true, false] as $expired) {
        expect(CallResolution::decide(MissingReceipt::Unavailable, $expired, true, null))->toBe(CallResolution::Unknown)
            ->and(CallResolution::decide(MissingReceipt::NotFound, $expired, false, null))->toBe(CallResolution::Unknown)
            ->and(CallResolution::decide(MissingReceipt::NotFound, $expired, true, hash('sha256', '{}')))->toBe(CallResolution::Unknown)
            ->and(CallResolution::decide(MissingReceipt::NotFound, $expired, true, null))
            ->toBe($expired ? CallResolution::Lost : CallResolution::Unknown);
    }
});

it('recovers the same receipt without submission and quarantines conflicting or expired bodies', function (): void {
    $fixture = new class extends FixtureTransport
    {
        public function receipt(string $key, string $text, array $policy): Receipt
        {
            throw new LogicException('duplicate submit');
        }
    };
    $work = new Work('job', 'lease', 'key', 'input', 'text', ['dictionary' => [], 'blacklist' => []], true, true);
    $receipt = $fixture->fetch($work);
    expect($receipt->requestKey)->toBe($work->key)
        ->and(CallResolution::decide($receipt, false, true, hash('sha256', $receipt->body)))->toBe(CallResolution::Submitted)
        ->and(CallResolution::decide($receipt, true, true, null))->toBe(CallResolution::Expired)
        ->and(CallResolution::decide($receipt, false, true, hash('sha256', 'other')))->toBe(CallResolution::Conflict);
});
