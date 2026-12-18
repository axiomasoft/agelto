<?php

declare(strict_types=1);

namespace App\Services\Procurement\Discovery\Execution;

use DomainException;
use Illuminate\Support\Facades\Config;

final readonly class CallBudget
{
    private function __construct(public int $lease, public int $resolution) {}

    public static function configured(bool $live): self
    {
        $deadline = Config::integer('outbound.standalone_operation.max_deadline_seconds');
        $request = Config::integer('llm.agenthub.connections.default.request_timeout_seconds');
        $commit = Config::integer('discovery.commit_budget_seconds');
        $skew = Config::integer('discovery.skew_margin_seconds');
        $lease = Config::integer('discovery.lease_seconds');

        // Submit and poll have independent deadlines. Allow a final in-flight poll,
        // then receipt and result reads (standalone read budget includes 35s).
        $transport = $deadline + max(10, $deadline) + 3 * min($deadline, $request + 35);
        if (min($deadline, $request, $commit, $skew) <= 0 || $lease < $transport + $commit + $skew) {
            throw new DomainException('invalid_discovery_lease');
        }

        $retention = $live ? Config::integer('discovery.result_retention_seconds') : 86400;
        if ($retention <= $lease + $commit + $skew) {
            throw new DomainException('result_retention_required');
        }

        return new self($lease, $retention - $commit - $skew);
    }
}
