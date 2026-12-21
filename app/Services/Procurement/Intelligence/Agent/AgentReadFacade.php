<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

use App\Models\User;
use App\Services\Procurement\Intelligence\Agent\Operations\AgentOperationInterface;
use App\Services\Procurement\Intelligence\Agent\Operations\AggregateOperation;
use App\Services\Procurement\Intelligence\Agent\Operations\CompareOperation;
use App\Services\Procurement\Intelligence\Agent\Operations\ContributorsOperation;
use App\Services\Procurement\Intelligence\Agent\Operations\EvidenceOperation;
use App\Services\Procurement\Intelligence\Agent\Operations\PackageOperation;
use App\Services\Procurement\Intelligence\Agent\Operations\SearchOperation;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Единый строго read-only фасад диспетчеризации операций агента (06.1a, 06.1b, S06, D01, I9).
 *
 * Гарантии:
 * - принимает только зарегистрированные read-only операции (`search`, `package`, `evidence`, `compare`, `aggregate`, `contributors`);
 * - жёстко отклоняет любые мутирующие/незарегистрированные операции и raw SQL;
 * - прогоняет каждый вызов через `AuthorizedIntelligenceReadGate` и опционально через `AgentBudgetGuard`.
 */
final readonly class AgentReadFacade
{
    /** @var array<string, AgentOperationInterface> */
    private array $operations;

    /**
     * @param  list<AgentOperationInterface>  $additionalOperations
     */
    public function __construct(
        private AuthorizedIntelligenceReadGate $gate = new AuthorizedIntelligenceReadGate,
        ?SearchOperation $search = null,
        ?PackageOperation $package = null,
        ?EvidenceOperation $evidence = null,
        ?CompareOperation $compare = null,
        ?AggregateOperation $aggregate = null,
        ?ContributorsOperation $contributors = null,
        array $additionalOperations = [],
    ) {
        $registry = [
            AgentOperationName::Search->value => $search ?? new SearchOperation(gate: $this->gate),
            AgentOperationName::Package->value => $package ?? new PackageOperation(gate: $this->gate),
            AgentOperationName::Evidence->value => $evidence ?? new EvidenceOperation(gate: $this->gate),
            AgentOperationName::Compare->value => $compare ?? new CompareOperation(gate: $this->gate),
            AgentOperationName::Aggregate->value => $aggregate ?? new AggregateOperation(gate: $this->gate),
            AgentOperationName::Contributors->value => $contributors ?? new ContributorsOperation(gate: $this->gate),
        ];

        foreach ($additionalOperations as $extra) {
            $registry[$extra->operationName()] = $extra;
        }

        $this->operations = $registry;
    }

    /**
     * @return list<string>
     */
    public function registeredOperations(): array
    {
        return array_keys($this->operations);
    }

    public function gate(): AuthorizedIntelligenceReadGate
    {
        return $this->gate;
    }

    /**
     * Строгая read-only диспетчеризация по имени операции из белого списка.
     *
     * @param  array<string, mixed>  $input
     *
     * @throws AgentInvalidRequestException
     * @throws AuthorizationException
     * @throws AgentSelectionExpiredException
     */
    public function dispatch(
        User $actor,
        string|AgentOperationName $operation,
        array $input = [],
    ): AgentOperationResponse {
        $name = $operation instanceof AgentOperationName
            ? $operation->value
            : strtolower(trim($operation));

        if ($name === '' || ! isset($this->operations[$name])) {
            throw new AgentInvalidRequestException(
                "Operation '{$name}' is not allowed in read-only agent facade.",
                'operation_not_allowed',
            );
        }

        $this->gate->assertNoMutationOrRawSql($input);

        return $this->operations[$name]->execute($actor, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function search(User $actor, array $input = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Search, $input);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function package(User $actor, int $procurementId, array $options = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Package, [
            ...$options,
            'procurement_id' => $procurementId,
        ]);
    }

    /**
     * @param  list<string>  $evidenceIds
     * @param  array<string, mixed>  $options
     */
    public function evidence(User $actor, array $evidenceIds, array $options = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Evidence, [
            ...$options,
            'evidence_ids' => $evidenceIds,
        ]);
    }

    /**
     * Выполняет read-only операцию под жёстким контролем бюджета `AgentBudgetGuard` (<= 8 вызовов, <= 45 с).
     *
     * @param  array<string, mixed>  $input
     */
    public function dispatchWithBudget(
        User $actor,
        AgentBudgetGuard $budget,
        string|AgentOperationName $operation,
        array $input = [],
    ): AgentOperationResponse {
        $name = $operation instanceof AgentOperationName
            ? $operation->value
            : strtolower(trim($operation));

        $selectionId = is_string($input['selection_id'] ?? null) ? $input['selection_id'] : null;

        return $budget->run(
            operation: $name,
            callback: fn (): AgentOperationResponse => $this->dispatch($actor, $name, $input),
            selectionId: $selectionId,
        );
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function compare(User $actor, int $procurementId, array $options = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Compare, [
            ...$options,
            'procurement_id' => $procurementId,
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function aggregate(User $actor, string $selectionId, string $metric, array $options = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Aggregate, [
            ...$options,
            'selection_id' => $selectionId,
            'metric' => $metric,
        ]);
    }

    /**
     * @param  array<string, mixed>  $options
     */
    public function contributors(User $actor, string $calculationId, array $options = []): AgentOperationResponse
    {
        return $this->dispatch($actor, AgentOperationName::Contributors, [
            ...$options,
            'calculation_id' => $calculationId,
        ]);
    }
}
