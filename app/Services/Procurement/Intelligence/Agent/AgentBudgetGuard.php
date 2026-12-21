<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Agent;

use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Жёсткий контроллер бюджета сессии агента (06.1b, S06, 05-search.md).
 *
 * Гарантии:
 * - не более `MAX_CALLS = 8` вызовов инструментов и не более `MAX_ELAPSED_SECONDS = 45.0` секунд
 *   на один ответ агента (лимиты нельзя поднять выше потолка через конструктор);
 * - при исчерпании бюджета вызовов или времени немедленно и детерминированно останавливает
 *   выполнение с `AgentOperationStatus::Partial` и `errorCode = 'budget_exhausted'` (без запуска callback);
 * - ведёт только обезличенную телеметрию (служебные ID, операция, статус, длительность) —
 *   исходные цитаты и закрытые фрагменты в телеметрию не сохраняются (S06).
 */
final class AgentBudgetGuard
{
    public const int MAX_CALLS = 8;

    public const float MAX_ELAPSED_SECONDS = 45.0;

    public const int MAX_CONTEXT_CHARS = 24000;

    private readonly int $maxCalls;

    private readonly float $maxElapsedSeconds;

    private readonly int $maxContextChars;

    /** @var Closure(): float */
    private readonly Closure $clock;

    private readonly float $startedAt;

    private int $callsUsed = 0;

    private int $contextCharsUsed = 0;

    /** @var list<array{call_index: int, call_id: string, operation: string, status: string, elapsed_ms: int, selection_id: ?string}> */
    private array $telemetry = [];

    /**
     * @param  (Closure(): float)|null  $clock  Монотонные или тестовые часы в секундах (по умолчанию `microtime(true)`).
     */
    public function __construct(
        int $maxCalls = self::MAX_CALLS,
        float $maxElapsedSeconds = self::MAX_ELAPSED_SECONDS,
        int $maxContextChars = self::MAX_CONTEXT_CHARS,
        ?Closure $clock = null,
    ) {
        if ($maxCalls < 1 || $maxCalls > self::MAX_CALLS) {
            throw new InvalidArgumentException(sprintf('maxCalls must be between 1 and %d.', self::MAX_CALLS));
        }

        if ($maxElapsedSeconds <= 0.0 || $maxElapsedSeconds > self::MAX_ELAPSED_SECONDS) {
            throw new InvalidArgumentException(sprintf('maxElapsedSeconds must be in (0, %.1f].', self::MAX_ELAPSED_SECONDS));
        }

        if ($maxContextChars < 100 || $maxContextChars > self::MAX_CONTEXT_CHARS) {
            throw new InvalidArgumentException(sprintf('maxContextChars must be between 100 and %d.', self::MAX_CONTEXT_CHARS));
        }

        $this->maxCalls = $maxCalls;
        $this->maxElapsedSeconds = $maxElapsedSeconds;
        $this->maxContextChars = $maxContextChars;
        $this->clock = $clock ?? static fn (): float => microtime(true);
        $this->startedAt = ($this->clock)();
    }

    public function callsUsed(): int
    {
        return $this->callsUsed;
    }

    public function callsRemaining(): int
    {
        return max(0, $this->maxCalls - $this->callsUsed);
    }

    public function elapsedSeconds(): float
    {
        return max(0.0, ($this->clock)() - $this->startedAt);
    }

    public function contextCharsUsed(): int
    {
        return $this->contextCharsUsed;
    }

    public function exhaustionReason(): ?string
    {
        if ($this->elapsedSeconds() >= $this->maxElapsedSeconds) {
            return 'budget_time_exhausted';
        }

        if ($this->callsUsed >= $this->maxCalls) {
            return 'budget_calls_exhausted';
        }

        if ($this->contextCharsUsed >= $this->maxContextChars) {
            return 'budget_context_exhausted';
        }

        return null;
    }

    public function isExhausted(): bool
    {
        return $this->exhaustionReason() !== null;
    }

    /**
     * Выполняет операцию под жёстким контролем бюджета вызовов и времени.
     * При исчерпании лимита callback НЕ вызывается, возвращается детерминированный `partial` + `budget_exhausted`.
     *
     * @param  callable(): AgentOperationResponse  $callback
     */
    public function run(
        string $operation,
        callable $callback,
        ?string $selectionId = null,
    ): AgentOperationResponse {
        $reason = $this->exhaustionReason();
        if ($reason !== null) {
            return $this->budgetExhaustedResponse($operation, $reason, $selectionId);
        }

        $callStarted = ($this->clock)();
        $this->callsUsed++;

        $response = $callback();

        $callFinished = ($this->clock)();
        $elapsedMs = (int) round(max(0.0, ($callFinished - $callStarted) * 1000.0));

        $encoded = json_encode($response->data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (is_string($encoded)) {
            $this->contextCharsUsed += mb_strlen($encoded, 'UTF-8');
        }

        $this->telemetry[] = [
            'call_index' => $this->callsUsed,
            'call_id' => $response->callId,
            'operation' => $response->operation,
            'status' => $response->status->value,
            'elapsed_ms' => $elapsedMs,
            'selection_id' => $response->selectionId ?? $selectionId,
        ];

        // Если во время этого вызова был превышен лимит времени 45 с, фиксируем предупреждение и partial-статус.
        $postReason = $this->elapsedSeconds() >= $this->maxElapsedSeconds ? 'budget_time_exhausted' : null;
        if ($postReason !== null) {
            $warnings = array_values(array_unique([...$response->warnings, 'budget_exhausted', $postReason]));

            return new AgentOperationResponse(
                callId: $response->callId,
                operation: $response->operation,
                status: AgentOperationStatus::Partial,
                snapshotId: $response->snapshotId,
                selectionId: $response->selectionId,
                asOf: $response->asOf,
                filters: $response->filters,
                coverage: $response->coverage,
                data: [
                    ...$response->data,
                    'budget' => $this->snapshot(),
                ],
                warnings: $warnings,
                cursor: $response->cursor,
                errorCode: $response->errorCode ?? 'budget_exhausted',
                errorMessage: $response->errorMessage ?? 'Agent time budget exhausted during operation.',
            );
        }

        return $response;
    }

    /**
     * @return array{
     *     calls_used: int,
     *     max_calls: int,
     *     calls_remaining: int,
     *     elapsed_seconds: float,
     *     max_elapsed_seconds: float,
     *     context_chars_used: int,
     *     max_context_chars: int,
     *     exhausted: bool,
     *     exhaustion_reason: ?string
     * }
     */
    public function snapshot(): array
    {
        $reason = $this->exhaustionReason();

        return [
            'calls_used' => $this->callsUsed,
            'max_calls' => $this->maxCalls,
            'calls_remaining' => $this->callsRemaining(),
            'elapsed_seconds' => round($this->elapsedSeconds(), 3),
            'max_elapsed_seconds' => $this->maxElapsedSeconds,
            'context_chars_used' => $this->contextCharsUsed,
            'max_context_chars' => $this->maxContextChars,
            'exhausted' => $reason !== null,
            'exhaustion_reason' => $reason,
        ];
    }

    /**
     * Обезличенный журнал вызовов без исходного текста документов и цитат (S06).
     *
     * @return list<array{call_index: int, call_id: string, operation: string, status: string, elapsed_ms: int, selection_id: ?string}>
     */
    public function telemetryLog(): array
    {
        return $this->telemetry;
    }

    private function budgetExhaustedResponse(
        string $operation,
        string $reason,
        ?string $selectionId,
    ): AgentOperationResponse {
        $callId = (string) Str::uuid7();
        $this->telemetry[] = [
            'call_index' => $this->callsUsed,
            'call_id' => $callId,
            'operation' => $operation,
            'status' => AgentOperationStatus::Partial->value,
            'elapsed_ms' => 0,
            'selection_id' => $selectionId,
        ];

        return new AgentOperationResponse(
            callId: $callId,
            operation: $operation,
            status: AgentOperationStatus::Partial,
            snapshotId: null,
            selectionId: $selectionId,
            asOf: CarbonImmutable::now('UTC')->toIso8601String(),
            filters: [],
            coverage: [],
            data: [
                'stopped_reason' => $reason,
                'partial_results_available' => $this->callsUsed > 0,
                'budget' => $this->snapshot(),
            ],
            warnings: ['budget_exhausted', $reason],
            cursor: null,
            errorCode: 'budget_exhausted',
            errorMessage: match ($reason) {
                'budget_time_exhausted' => sprintf('Agent time budget exceeded (limit %.1f s).', $this->maxElapsedSeconds),
                'budget_context_exhausted' => sprintf('Agent context budget exceeded (limit %d chars).', $this->maxContextChars),
                default => sprintf('Agent call budget exceeded (limit %d calls).', $this->maxCalls),
            },
        );
    }
}
