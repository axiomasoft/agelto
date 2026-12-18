<?php

declare(strict_types=1);

namespace App\Services\Procurement\Proxyma\Budget;

use InvalidArgumentException;

/**
 * Корреляционные ограничения («бегунки») и пресеты баланса производительности для `pxm_budgets`.
 *
 * Гарантирует:
 * 1. Для локальных сервисов (AgentHub, loopback, RFC1918) `egress-origin` и `route-origin`
 *    не могут быть строже `origin`, а `max_inflight` не ниже `max_concurrency` аккаунтов.
 * 2. Для внешних площадок действуют жёсткие безопасные границы (min/max),
 *    исключающие как случайный бан, так и удушение прогона.
 * 3. Пресеты учитывают коэффициент ~10x (1:10): 1 карточка (`detail`) порождает ~10 документов
 *    (`download`/`prepare`/`screening`/`extraction`).
 */
final readonly class ProxymaBudgetGuard
{
    public const int LOCAL_MIN_EMISSION_US = 50_000;       // 20 req/s (1200/min)

    public const int LOCAL_MAX_EMISSION_US = 1_000_000;    // 1 req/s (60/min)

    public const int LOCAL_MIN_BURST = 2;

    public const int LOCAL_MAX_BURST = 32;

    public const int LOCAL_MIN_INFLIGHT = 2;

    public const int LOCAL_MAX_INFLIGHT = 64;

    public const int EXTERNAL_MIN_EMISSION_US = 500_000;   // не чаще 2 req/s (120/min)

    public const int EXTERNAL_MAX_EMISSION_US = 15_000_000; // не реже 4/min

    public const int EXTERNAL_MIN_BURST = 1;

    public const int EXTERNAL_MAX_BURST = 5;

    public const int EXTERNAL_MIN_INFLIGHT = 1;

    public const int EXTERNAL_MAX_INFLIGHT = 16;

    public const int EXTERNAL_ROUTE_MAX_INFLIGHT = 8;

    public static function isLocalHost(string $host): bool
    {
        $normalized = strtolower(trim($host));
        if ($normalized === '' || $normalized === 'localhost' || $normalized === 'host.docker.internal') {
            return true;
        }
        if (str_contains($normalized, 'agenthub')) {
            return true;
        }
        if ($normalized === '::1' || str_starts_with($normalized, '127.')) {
            return true;
        }
        if (str_starts_with($normalized, '10.') || str_starts_with($normalized, '192.168.')) {
            return true;
        }
        if (preg_match('/^172\.(1[6-9]|2\d|3[0-1])\./', $normalized) === 1) {
            return true;
        }

        return false;
    }

    public static function extractOrigin(string $scopeKey): ?string
    {
        if (preg_match('#(https?://[^\s]+)$#i', $scopeKey, $matches) === 1) {
            return rtrim($matches[1], '/');
        }

        return null;
    }

    public static function isLocalScope(string $scopeKey): bool
    {
        $origin = self::extractOrigin($scopeKey);
        if ($origin === null) {
            return false;
        }
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && self::isLocalHost($host);
    }

    public static function originScopeKeyFor(string $scopeKey): ?string
    {
        if (str_starts_with($scopeKey, 'origin:')) {
            return null;
        }
        $origin = self::extractOrigin($scopeKey);

        return $origin !== null ? 'origin:'.$origin : null;
    }

    /**
     * Проверяет параметры бюджета по корреляционным правилам.
     * Возвращает список нарушений (пустой список = валидно).
     *
     * @param  array{emission_interval_us: int, burst: int, max_inflight: int}|null  $originBudget
     * @return list<string>
     */
    public function validate(
        string $scopeKey,
        int $emissionIntervalUs,
        int $burst,
        int $maxInflight,
        ?array $originBudget = null,
        ?int $accountMaxConcurrency = null,
    ): array {
        $errors = [];
        $isLocal = self::isLocalScope($scopeKey);
        $isSubScope = str_starts_with($scopeKey, 'egress-origin:') || str_starts_with($scopeKey, 'route-origin:');

        if ($isLocal) {
            if ($emissionIntervalUs < self::LOCAL_MIN_EMISSION_US || $emissionIntervalUs > self::LOCAL_MAX_EMISSION_US) {
                $errors[] = sprintf(
                    'Локальный сервис (%s): emission_interval_us=%d вне допустимого диапазона [%d..%d] мкс.',
                    $scopeKey,
                    $emissionIntervalUs,
                    self::LOCAL_MIN_EMISSION_US,
                    self::LOCAL_MAX_EMISSION_US,
                );
            }
            if ($burst < self::LOCAL_MIN_BURST || $burst > self::LOCAL_MAX_BURST) {
                $errors[] = sprintf(
                    'Локальный сервис (%s): burst=%d вне допустимого диапазона [%d..%d].',
                    $scopeKey,
                    $burst,
                    self::LOCAL_MIN_BURST,
                    self::LOCAL_MAX_BURST,
                );
            }
            $minInflight = max(self::LOCAL_MIN_INFLIGHT, $accountMaxConcurrency ?? 0);
            if ($maxInflight < $minInflight || $maxInflight > self::LOCAL_MAX_INFLIGHT) {
                $errors[] = sprintf(
                    'Локальный сервис (%s): max_inflight=%d вне допустимого диапазона [%d..%d]%s.',
                    $scopeKey,
                    $maxInflight,
                    $minInflight,
                    self::LOCAL_MAX_INFLIGHT,
                    $accountMaxConcurrency !== null ? " (учтён max_concurrency аккаунтов={$accountMaxConcurrency})" : '',
                );
            }
            if ($isSubScope && $originBudget !== null) {
                if ($emissionIntervalUs > $originBudget['emission_interval_us']) {
                    $errors[] = sprintf(
                        'Корреляция (%s): локальный sub-scope emission_interval_us=%d строже origin (%d).',
                        $scopeKey,
                        $emissionIntervalUs,
                        $originBudget['emission_interval_us'],
                    );
                }
                if ($burst < $originBudget['burst']) {
                    $errors[] = sprintf(
                        'Корреляция (%s): локальный sub-scope burst=%d строже origin (%d).',
                        $scopeKey,
                        $burst,
                        $originBudget['burst'],
                    );
                }
                if ($maxInflight < $originBudget['max_inflight']) {
                    $errors[] = sprintf(
                        'Корреляция (%s): локальный sub-scope max_inflight=%d строже origin (%d).',
                        $scopeKey,
                        $maxInflight,
                        $originBudget['max_inflight'],
                    );
                }
            }

            return $errors;
        }

        // Внешние площадки: защита от бана и от удушения прогона.
        if ($emissionIntervalUs < self::EXTERNAL_MIN_EMISSION_US || $emissionIntervalUs > self::EXTERNAL_MAX_EMISSION_US) {
            $errors[] = sprintf(
                'Внешний origin (%s): emission_interval_us=%d вне безопасных границ [%d..%d] мкс.',
                $scopeKey,
                $emissionIntervalUs,
                self::EXTERNAL_MIN_EMISSION_US,
                self::EXTERNAL_MAX_EMISSION_US,
            );
        }
        if ($burst < self::EXTERNAL_MIN_BURST || $burst > self::EXTERNAL_MAX_BURST) {
            $errors[] = sprintf(
                'Внешний origin (%s): burst=%d вне безопасных границ [%d..%d].',
                $scopeKey,
                $burst,
                self::EXTERNAL_MIN_BURST,
                self::EXTERNAL_MAX_BURST,
            );
        }
        $maxAllowedInflight = $isSubScope ? self::EXTERNAL_ROUTE_MAX_INFLIGHT : self::EXTERNAL_MAX_INFLIGHT;
        if ($maxInflight < self::EXTERNAL_MIN_INFLIGHT || $maxInflight > $maxAllowedInflight) {
            $errors[] = sprintf(
                'Внешний origin (%s): max_inflight=%d вне безопасных границ [%d..%d].',
                $scopeKey,
                $maxInflight,
                self::EXTERNAL_MIN_INFLIGHT,
                $maxAllowedInflight,
            );
        }
        if ($isSubScope && $originBudget !== null && $maxInflight > $originBudget['max_inflight']) {
            $errors[] = sprintf(
                'Корреляция (%s): внешний sub-scope max_inflight=%d превышает origin (%d).',
                $scopeKey,
                $maxInflight,
                $originBudget['max_inflight'],
            );
        }

        return $errors;
    }

    /**
     * Пресеты баланса производительности с учётом коэффициента ~10x (1 detail -> ~10 документов).
     *
     * @return array<string, array{emission_interval_us: int, burst: int, max_inflight: int, description: string}>
     */
    public function presets(?int $accountMaxConcurrency = null): array
    {
        $localInflight = min(self::LOCAL_MAX_INFLIGHT, max(12, $accountMaxConcurrency ?? 12));

        return [
            'agenthub-local' => [
                'emission_interval_us' => 250_000, // 240 req/min
                'burst' => 8,
                'max_inflight' => $localInflight,
                'description' => 'Локальный AgentHub (конвейер документов ~10x к detail, без локальных rate_limit)',
            ],
            ...$this->platformPresets(),
        ];
    }

    /** @return array<string, array{emission_interval_us: int, burst: int, max_inflight: int, description: string}> */
    private function platformPresets(): array
    {
        $presets = [];
        foreach (config()->array('platforms.budget_presets') as $name => $values) {
            if (! is_string($name) || $name === 'agenthub-local' || ! is_array($values)
                || ! is_int($values['emission_interval_us'] ?? null)
                || ! is_int($values['burst'] ?? null)
                || ! is_int($values['max_inflight'] ?? null)
                || ! is_string($values['description'] ?? null)) {
                throw new InvalidArgumentException("Некорректный пресет platforms.budget_presets.{$name}");
            }

            $presets[$name] = [
                'emission_interval_us' => $values['emission_interval_us'],
                'burst' => $values['burst'],
                'max_inflight' => $values['max_inflight'],
                'description' => $values['description'],
            ];
        }

        return $presets;
    }

    /**
     * @return array{emission_interval_us: int, burst: int, max_inflight: int, description: string}
     */
    public function preset(string $name, ?int $accountMaxConcurrency = null): array
    {
        $presets = $this->presets($accountMaxConcurrency);
        if (! isset($presets[$name])) {
            throw new InvalidArgumentException("Неизвестный пресет '{$name}'. Доступно: ".implode(', ', array_keys($presets)));
        }

        return $presets[$name];
    }
}
