<?php

declare(strict_types=1);

namespace App\Services\Procurement\Parsing\Engine;

use App\Dto\Procurement\Parsing\Extraction\DriftSignal;
use App\Enums\Procurement\Parsing\DriftSeverity;
use App\Enums\Telemetry\LogChannel;
use App\Repositories\Procurement\Parsing\ParsingDriftSignalRepository;
use App\Services\Procurement\Platform\Contracts\DriftCollector;
use Throwable;

/**
 * Делает дрейф вёрстки видимым: каждый новый сигнал сразу пишется в канал `platforms`
 * со стабильным кодом `parsing.drift_detected`, а буфер текущего разбора доступен вызывающему.
 *
 * Запись в журнал, а не в БД: парсеры работают внутри fetch/finalize, где лишние запросы
 * и транзакции запрещены. Повтор того же сигнала в одном разборе не пишется второй раз,
 * буфер ограничен, чтобы долгоживущий worker не копил сигналы без конца.
 */
final class LoggingDriftCollector implements DriftCollector
{
    private const int MAX_SIGNALS = 100;

    /** @var array<string, DriftSignal> */
    private array $signals = [];

    public function __construct(
        private readonly ?ParsingDriftSignalRepository $store = null,
    ) {}

    public function record(DriftSignal $signal): void
    {
        $key = implode("\0", [$signal->signalCode, $signal->stage->value, $signal->fieldOrSelector]);
        if (isset($this->signals[$key]) || count($this->signals) >= self::MAX_SIGNALS) {
            return;
        }
        $this->signals[$key] = $signal;

        $context = $signal->toArray();
        match ($signal->severity) {
            DriftSeverity::Critical => LogChannel::Platforms->error('parsing.drift_detected', $context),
            DriftSeverity::Warning => LogChannel::Platforms->warning('parsing.drift_detected', $context),
        };

        if ($this->store !== null) {
            try {
                $this->store->record($signal);
            } catch (Throwable) {
                // Ошибка записи витрины дрейфа не должна прерывать парсинг страницы.
            }
        }
    }

    /**
     * @return list<DriftSignal>
     */
    public function signals(): array
    {
        return array_values($this->signals);
    }

    public function hasCritical(): bool
    {
        return array_any(
            $this->signals,
            static fn (DriftSignal $signal): bool => $signal->severity === DriftSeverity::Critical,
        );
    }

    public function clear(): void
    {
        $this->signals = [];
    }
}
