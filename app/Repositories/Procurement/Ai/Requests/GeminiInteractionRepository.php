<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Ai\Requests;

use App\Dto\Procurement\Ai\Execution\InteractionScope;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Dto\Procurement\Process\Primitives\WorkId;
use App\Enums\Procurement\Ai\Execution\RuntimeNamespace;
use App\Repositories\Procurement\Ai\PipelineRunStateRepository;
use App\Repositories\Procurement\Process\Support\CallerTransaction;
use ControLlm\Domain\Dto\Requests\RequestIdentity;
use ControLlm\Domain\Enums\OperationPurpose;

final readonly class GeminiInteractionRepository
{
    private const string INTERACTION_ID_GROUP = RuntimeNamespace::LlmRunGeminiInteraction->value;

    private const string FILE_POLL_GROUP = RuntimeNamespace::LlmGeminiFilePoll->value;

    private const int MAX_FILE_POLLS = 10;

    public function __construct(
        private PipelineRunStateRepository $runStates,
    ) {}

    public function storeCallInteraction(
        string $physicalCallId,
        ProcessUuid $runId,
        string $interactionId,
        string $account,
        ?string $catalogAccountId,
        string $model,
        ?string $predecessorId,
        string $scope,
        bool $documentBearing = true,
        ?int $usedTokens = null,
    ): void {
        if ($physicalCallId === '' || $interactionId === '' || ! $documentBearing || $scope === InteractionScope::screening()->value) {
            return;
        }

        $now = now();
        $this->runStates->putCallInteraction(
            $physicalCallId,
            json_encode([
                'run_id' => $runId->value,
                'physical_call_id' => $physicalCallId,
                'account' => $account,
                'catalog_account_id' => $catalogAccountId,
                'model' => $model,
                'scope' => $scope,
                'predecessor_id' => $predecessorId,
                'interaction_id' => $interactionId,
                'document_bearing' => true,
                'used_tokens' => $usedTokens,
                'updated_at' => $now->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
            at: $now,
        );
    }

    /**
     * @return ?array{
     *     run_id: string,
     *     physical_call_id: string,
     *     account: string,
     *     catalog_account_id: ?string,
     *     model: string,
     *     scope: string,
     *     predecessor_id: ?string,
     *     interaction_id: string,
     *     document_bearing: bool,
     *     used_tokens: ?int
     * }
     */
    public function callInteraction(string $physicalCallId): ?array
    {
        if ($physicalCallId === '') {
            return null;
        }

        $raw = $this->runStates->getCallInteraction($physicalCallId);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded)
            || ! is_string($decoded['run_id'] ?? null)
            || ! is_string($decoded['account'] ?? null)
            || ! is_string($decoded['model'] ?? null)
            || ! is_string($decoded['scope'] ?? null)
            || ! is_string($decoded['interaction_id'] ?? null)
            || $decoded['interaction_id'] === ''
            || ($decoded['document_bearing'] ?? true) !== true) {
            return null;
        }

        return [
            'run_id' => $decoded['run_id'],
            'physical_call_id' => $physicalCallId,
            'account' => $decoded['account'],
            'catalog_account_id' => is_string($decoded['catalog_account_id'] ?? null) ? $decoded['catalog_account_id'] : null,
            'model' => $decoded['model'],
            'scope' => $decoded['scope'],
            'predecessor_id' => is_string($decoded['predecessor_id'] ?? null) ? $decoded['predecessor_id'] : null,
            'interaction_id' => $decoded['interaction_id'],
            'document_bearing' => true,
            'used_tokens' => is_int($decoded['used_tokens'] ?? null) ? $decoded['used_tokens'] : null,
        ];
    }

    public function storeInteractionId(
        ProcessUuid $runId,
        string $interactionId,
        ?string $account = null,
        ?string $model = null,
        ?WorkId $workId = null,
        ?string $predecessorId = null,
        bool $documentBearing = true,
        ?string $scopeOverride = null,
        ?string $catalogAccountId = null,
        ?int $usedTokens = null,
    ): void {
        if ($interactionId === '' || ! $documentBearing || $scopeOverride === InteractionScope::screening()->value) {
            return;
        }

        $scope = $scopeOverride ?? ($workId !== null ? InteractionScope::work($workId)->value : ($account !== null || $model !== null ? InteractionScope::discovery()->value : null));
        $name = $this->interactionKey($runId, $account, $model, $scope, $catalogAccountId);
        $now = now();
        $this->runStates->putRunState(
            $runId->value,
            self::INTERACTION_ID_GROUP,
            json_encode([
                'run_id' => $runId->value,
                'account' => $account,
                'catalog_account_id' => $catalogAccountId,
                'model' => $model,
                'scope' => $scope,
                'predecessor_id' => $predecessorId,
                'interaction_id' => $interactionId,
                'document_bearing' => true,
                'used_tokens' => $usedTokens,
                'updated_at' => $now->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
            stateKey: $name,
            at: $now,
        );
    }

    public function storeInteractionCheckpointLocked(
        ProcessUuid $runId,
        string $interactionId,
        string $account,
        string $model,
        ?string $predecessorId,
        string $scope,
        bool $documentBearing = true,
        ?string $catalogAccountId = null,
        ?int $usedTokens = null,
    ): void {
        CallerTransaction::require('Gemini continuation checkpoint');
        $this->storeInteractionId(
            runId: $runId,
            interactionId: $interactionId,
            account: $account,
            model: $model,
            predecessorId: $predecessorId,
            documentBearing: $documentBearing,
            scopeOverride: $scope,
            catalogAccountId: $catalogAccountId,
            usedTokens: $usedTokens,
        );
    }

    public function interactionId(
        ProcessUuid $runId,
        ?string $account = null,
        ?string $model = null,
        ?WorkId $workId = null,
        ?string $catalogAccountId = null,
    ): ?string {
        if ($account === null && $model === null && $workId === null && $catalogAccountId === null) {
            return $this->readScopedInteractionId($runId, $runId->value, null, null, null);
        }

        if ($workId !== null) {
            $workScoped = $this->readScopedInteractionId(
                $runId,
                $this->interactionKey($runId, $account, $model, InteractionScope::work($workId)->value, $catalogAccountId),
                $account,
                $model,
                $catalogAccountId,
            );
            if ($workScoped !== null) {
                return $workScoped;
            }
        }

        return $this->readScopedInteractionId(
            $runId,
            $this->interactionKey($runId, $account, $model, 'discovery', $catalogAccountId),
            $account,
            $model,
            $catalogAccountId,
        );
    }

    /**
     * @return ?array{run_id: ?string, account: string, catalog_account_id: ?string, model: string, scope: string, predecessor_id: ?string, interaction_id: string, document_bearing: bool, used_tokens: ?int}
     */
    public function interactionRecord(ProcessUuid $runId, string $account, string $model, string $scope, ?string $catalogAccountId = null): ?array
    {
        $raw = $this->runStates->getRunState($runId->value, self::INTERACTION_ID_GROUP, $this->interactionKey($runId, $account, $model, $scope, $catalogAccountId));

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_string($decoded['interaction_id'] ?? null) || $decoded['interaction_id'] === '') {
            return null;
        }
        if (($decoded['document_bearing'] ?? true) !== true) {
            return null;
        }
        if (($decoded['account'] ?? null) !== $account
            || ($decoded['catalog_account_id'] ?? null) !== $catalogAccountId
            || ($decoded['model'] ?? null) !== $model) {
            return null;
        }

        return [
            'run_id' => is_string($decoded['run_id'] ?? null) ? $decoded['run_id'] : null,
            'account' => $account,
            'catalog_account_id' => is_string($decoded['catalog_account_id'] ?? null) ? $decoded['catalog_account_id'] : null,
            'model' => $model,
            'scope' => is_string($decoded['scope'] ?? null) ? $decoded['scope'] : $scope,
            'predecessor_id' => is_string($decoded['predecessor_id'] ?? null) ? $decoded['predecessor_id'] : null,
            'interaction_id' => $decoded['interaction_id'],
            'document_bearing' => true,
            'used_tokens' => is_int($decoded['used_tokens'] ?? null) ? $decoded['used_tokens'] : null,
        ];
    }

    private function readScopedInteractionId(ProcessUuid $runId, string $name, ?string $expectedAccount, ?string $expectedModel, ?string $expectedCatalogAccountId): ?string
    {
        $raw = $this->runStates->getRunState($runId->value, self::INTERACTION_ID_GROUP, $name);

        if (! is_string($raw) || $raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);
        if (! is_array($decoded) || ! is_string($decoded['interaction_id'] ?? null) || $decoded['interaction_id'] === '') {
            return null;
        }
        if (($decoded['document_bearing'] ?? true) === false) {
            return null;
        }
        if ($expectedAccount !== null && ($decoded['account'] ?? null) !== $expectedAccount) {
            return null;
        }
        if (($decoded['catalog_account_id'] ?? null) !== $expectedCatalogAccountId) {
            return null;
        }
        if ($expectedModel !== null && ($decoded['model'] ?? null) !== $expectedModel) {
            return null;
        }

        return $decoded['interaction_id'];
    }

    private function interactionKey(ProcessUuid $runId, ?string $account, ?string $model, ?string $scope, ?string $catalogAccountId = null): string
    {
        if ($account === null && $model === null && $scope === null && $catalogAccountId === null) {
            return $runId->value;
        }
        if ($catalogAccountId !== null && $catalogAccountId !== '') {
            return $runId->value.':'.sha1((string) $account."\0".$catalogAccountId."\0".(string) $model."\0".($scope ?? InteractionScope::discovery()->value));
        }

        return $runId->value.':'.sha1((string) $account."\0".(string) $model."\0".($scope ?? InteractionScope::discovery()->value));
    }

    public function filePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): int
    {
        $raw = $this->runStates->getRunState($runId->value, self::FILE_POLL_GROUP, $workId->value->value.':'.$fileKeyHash);
        if (! is_string($raw) || $raw === '') {
            return 0;
        }
        $decoded = json_decode($raw, true);
        $ordinal = is_array($decoded) ? ($decoded['ordinal'] ?? 0) : 0;

        return is_int($ordinal) && $ordinal >= 0 ? $ordinal : 0;
    }

    public function advanceFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $completedOrdinal): void
    {
        $now = now();
        $this->runStates->putRunState(
            $runId->value,
            self::FILE_POLL_GROUP,
            json_encode(['ordinal' => $completedOrdinal + 1, 'updated_at' => $now->toIso8601String()], JSON_THROW_ON_ERROR),
            stateKey: $workId->value->value.':'.$fileKeyHash,
            at: $now,
        );
    }

    public function clearFilePollOrdinal(ProcessUuid $runId, WorkId $workId, string $fileKeyHash): void
    {
        $this->runStates->deleteRunState($runId->value, self::FILE_POLL_GROUP, $workId->value->value.':'.$fileKeyHash);
    }

    public function filePollReplayIntentId(ProcessUuid $runId, WorkId $workId, string $fileKeyHash, int $ordinal): string
    {
        return ProcessUuid::derived('file-poll:'.$runId->value.':'.$workId->value->value.':'.$fileKeyHash.':'.$ordinal)->value;
    }

    public function isAuthorizedFilePollReplayIntent(ProcessUuid $runId, WorkId $workId, RequestIdentity $identity): bool
    {
        if ($identity->purpose !== OperationPurpose::Lookup) {
            return false;
        }
        $ordinal = $this->filePollOrdinal($runId, $workId, $identity->inputHash);
        if ($ordinal < 0 || $ordinal >= self::MAX_FILE_POLLS) {
            return false;
        }

        return hash_equals(
            $this->filePollReplayIntentId($runId, $workId, $identity->inputHash, $ordinal),
            $identity->replayIntentId,
        );
    }
}
