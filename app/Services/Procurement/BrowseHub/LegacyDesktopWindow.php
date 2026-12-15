<?php

declare(strict_types=1);

namespace App\Services\Procurement\BrowseHub;

/**
 * Снимки храним отдельно от Redis. Берём последний замер не позднее начала
 * суток, чтобы округление интервала никогда не скрывало старый запрос.
 */
final class LegacyDesktopWindow
{
    private const int DAY = 86400;

    public const string TRAFFIC = 'browsehub.success';

    /** @var array<int, array<string, int>> */
    private array $samples = [];

    private string $reason = 'initial';

    private ?string $run = null;

    private ?string $incident = null;

    /** @return array{samples: array<int, array<string, int>>, reason: string, run: ?string, incident: ?string} */
    public function state(): array
    {
        return [
            'samples' => $this->samples,
            'reason' => $this->reason,
            'run' => $this->run,
            'incident' => $this->incident,
        ];
    }

    /** @param array{samples: array<int, array<string, int>>, reason: string, run: ?string, incident: ?string} $state */
    public static function restore(array $state): self
    {
        $window = new self;
        $window->samples = $state['samples'];
        $window->reason = $state['reason'];
        $window->run = $state['run'];
        $window->incident = $state['incident'];

        return $window;
    }

    /**
     * @param  array<string, int>  $totals
     * @return array<string, mixed>
     */
    public function sample(int $now, array $totals, string $run, ?string $incident, bool $reset): array
    {
        $last = array_key_last($this->samples);
        $reason = match (true) {
            $this->run !== null && $this->run !== $run => 'restart',
            $this->incident !== $incident => str_starts_with($incident ?? '', 'reset:') ? 'reset' : 'unavailable',
            $last === null => 'initial',
            $reset || $this->regressed($this->samples[$last], $totals) => 'reset',
            $now < $last || $now - $last > 90 => 'gap',
            default => null,
        };
        if ($reason !== null) {
            $this->samples = [];
            $this->reason = $reason;
        }
        $this->run = $run;
        $this->incident = $incident;
        // Повторный запуск в той же секунде не должен сдвинуть исходную точку.
        $this->samples[$now] ??= $totals;
        $start = array_key_first($this->samples);
        foreach ($this->samples as $time => $sample) {
            if ($time > $now - self::DAY) {
                break;
            }
            if ($time > $start) {
                unset($this->samples[$start]);
                $start = $time;
            }
        }

        $lastTraffic = $start;
        $maxSilence = 0;
        $startSample = $this->samples[$start] ?? [];
        $previousTraffic = $startSample[self::TRAFFIC] ?? 0;
        foreach ($this->samples as $time => $sample) {
            $sampleTraffic = $sample[self::TRAFFIC] ?? 0;
            if ($sampleTraffic > $previousTraffic) {
                $maxSilence = max($maxSilence, $time - $lastTraffic);
                $lastTraffic = $time;
                $previousTraffic = $sampleTraffic;
            }
        }

        $delta = [];
        foreach ($totals as $route => $count) {
            $delta[$route] = $count - ($startSample[$route] ?? 0);
        }
        $traffic = $delta[self::TRAFFIC] ?? 0;
        unset($delta[self::TRAFFIC]);

        $status = match (true) {
            $now - $start < self::DAY => 'incomplete',
            array_sum($delta) > 0 => 'legacy_traffic',
            $traffic === 0 => 'no_traffic',
            default => 'verify_stations',
        };

        return [
            'status' => $status,
            'window_started_at' => gmdate(DATE_ATOM, $start),
            'observed_at' => gmdate(DATE_ATOM, $now),
            'observed_seconds' => $now - $start,
            'last_interruption' => $this->reason,
            'legacy_delta' => $delta,
            'browsehub_success_delta' => $traffic,
            'max_success_sample_gap_seconds' => max($maxSilence, $now - $lastTraffic),
        ];
    }

    /**
     * @param  array<string, int>  $previous
     * @param  array<string, int>  $totals
     */
    private function regressed(array $previous, array $totals): bool
    {
        if (array_keys($previous) !== array_keys($totals)) {
            return true;
        }
        foreach ($totals as $name => $count) {
            if (! array_key_exists($name, $previous) || $previous[$name] > $count) {
                return true;
            }
        }

        return false;
    }
}
