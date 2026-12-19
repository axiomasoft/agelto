<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Provider\Async;

use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Support\Json\StringKeyMap;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Domain\Dto\Requests\VerifiedReceipt;
use Illuminate\Container\Container;
use Illuminate\Support\Str;

final readonly class AgentHubRecoveryState
{
    public function __construct(
        private ?PipelineRunStateRepository $runStates,
    ) {}

    public function jitteredDelay(int $baseSeconds, int $maxSeconds = 3600): int
    {
        $clamped = max(1, min($maxSeconds, $baseSeconds));
        $spread = (int) floor($clamped * 0.2);
        if ($spread < 1) {
            return $clamped;
        }

        return max(1, min($maxSeconds, random_int($clamped - $spread, $clamped + $spread)));
    }

    public function referenceFileIdForReceipt(VerifiedReceipt $receipt): ?string
    {
        $raw = $this->runStates()->getCallInteraction($receipt->call->authorization->physicalCallId);
        if ($raw === null) {
            return null;
        }

        $decoded = json_decode($raw, true);
        $ids = is_array($decoded) ? ($decoded['reference_file_ids'] ?? null) : null;
        if (! is_array($ids)) {
            return null;
        }

        foreach ($ids as $id) {
            if (is_string($id) && Str::isUuid($id)) {
                return $id;
            }
        }

        return null;
    }

    /** @param list<string> $referenceFileIds */
    public function storeReferences(string $physicalCallId, array $referenceFileIds): void
    {
        $this->runStates()->putCallInteraction(
            $physicalCallId,
            CanonicalJson::encode(['reference_file_ids' => $referenceFileIds]),
            ttlDays: null,
        );
    }

    private function runStates(): PipelineRunStateRepository
    {
        if (isset($this->runStates)) {
            return $this->runStates;
        }

        $container = Container::getInstance();

        return $container->bound(PipelineRunStateRepository::class) || class_exists(PipelineRunStateRepository::class)
            ? $container->make(PipelineRunStateRepository::class)
            : new PipelineRunStateRepository;
    }

    /** @return array<string, mixed> */
    private function callState(string $physical): array
    {
        if (! Container::getInstance()->bound('db')) {
            return [];
        }
        $raw = $this->runStates()->getCallInteraction($physical);
        if ($raw === null) {
            return [];
        }

        return StringKeyMap::from(json_decode($raw, true));
    }

    public function nextRecoveryBackoffDelay(string $physical): int
    {
        $state = $this->callState($physical);
        $rawAttempts = $state['recovery_attempts'] ?? 0;
        $attempts = is_int($rawAttempts) ? max(0, $rawAttempts) : 0;
        $base = min(3600, 15 * (1 << min(8, $attempts)));

        return $this->jitteredDelay($base, 3600);
    }

    public function recordRecoveryState(string $physical, bool $incrementAttempts = false, ?string $unknownReason = null): void
    {
        if (! Container::getInstance()->bound('db')) {
            return;
        }
        $state = $this->callState($physical);
        if ($incrementAttempts) {
            $rawAttempts = $state['recovery_attempts'] ?? 0;
            $attempts = is_int($rawAttempts) ? max(0, $rawAttempts) : 0;
            $state['recovery_attempts'] = $attempts + 1;
        }
        if ($unknownReason !== null) {
            $state['unknown_reason'] = $unknownReason;
        }
        $this->runStates()->putCallInteraction($physical, CanonicalJson::encode($state), ttlDays: null);
    }
}
