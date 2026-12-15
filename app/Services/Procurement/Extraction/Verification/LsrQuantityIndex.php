<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Verification;

use App\Dto\Procurement\Ai\Verification\VerifiableRow;
use App\Dto\Procurement\Ai\Verification\VerificationDiagnostic;
use App\Support\Numbers\EstimateBcMath;
use App\Support\Numbers\UnitNormalizer;

/**
 * Объёмы позиций ЛСР с одним префиксом названия. Ищем любое совпадение в пределах допуска,
 * а пример для диагностики выбираем в исходном порядке документа, до сортировки объёмов.
 */
final class LsrQuantityIndex
{
    /** @var array<string, array{position: int, first: numeric-string, volumes: list<numeric-string>}> */
    private readonly array $byUnit;

    /** @var list<numeric-string>|null */
    private ?array $allVolumes = null;

    /** @param  list<VerifiableRow>  $rows */
    public function __construct(array $rows)
    {
        $groups = [];
        foreach ($rows as $position => $row) {
            $quantity = EstimateBcMath::parse($row->quantity);
            if ($quantity === null) {
                continue;
            }

            $unit = UnitNormalizer::normalize($row->unit);
            $base = UnitNormalizer::canonicalBase($unit['unit_base']);
            $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($quantity, $unit['unit_multiplier']));
            $groups[$base] ??= ['position' => $position, 'first' => $scaled, 'volumes' => []];
            $groups[$base]['volumes'][] = $scaled;
        }

        foreach ($groups as &$group) {
            self::sortVolumes($group['volumes']);
        }
        unset($group);
        $this->byUnit = $groups;
    }

    /**
     * @param  numeric-string  $quantity
     * @param  numeric-string  $tolerance
     */
    public function mismatch(VerifiableRow $row, string $quantity, string $tolerance): ?VerificationDiagnostic
    {
        if ($this->byUnit === []) {
            return null;
        }

        $unit = UnitNormalizer::normalize($row->unit);
        $base = UnitNormalizer::canonicalBase($unit['unit_base']);
        $scaled = EstimateBcMath::roundQuantity(EstimateBcMath::mul($quantity, $unit['unit_multiplier']));
        $firstUnit = array_key_first($this->byUnit);

        // Пустая единица ВОР допускает любую единицу ЛСР и наоборот.
        if ($base === '') {
            if (self::contains($this->allVolumes(), $scaled, $tolerance)) {
                return null;
            }
            $first = $this->byUnit[$firstUnit];
        } else {
            $first = null;
            foreach ([$base, ''] as $candidate) {
                $group = $this->byUnit[$candidate] ?? null;
                if ($group === null) {
                    continue;
                }
                if (self::contains($group['volumes'], $scaled, $tolerance)) {
                    return null;
                }
                if ($first === null || $group['position'] < $first['position']) {
                    $first = $group;
                }
            }
        }

        if ($first === null) {
            return new VerificationDiagnostic(
                code: 'vor_lsr_unit_mismatch',
                level: 4,
                severity: 'warning',
                message: "Сверка ВОР↔ЛСР (row_index={$row->rowIndex}): несовместимые единицы измерения «{$base}» (ВОР) и «{$firstUnit}» (ЛСР).",
                rowIndex: $row->rowIndex,
                expected: (string) $firstUnit,
                actual: $base,
                nonReaskable: true,
            );
        }

        $expected = $first['first'];

        return new VerificationDiagnostic(
            code: 'vor_lsr_volume_mismatch',
            level: 4,
            severity: 'warning',
            message: "Сверка ВОР↔ЛСР (row_index={$row->rowIndex}): объём ВОР ({$scaled} {$base}) ≠ объёму ЛСР ({$expected} {$base}).",
            rowIndex: $row->rowIndex,
            expected: $expected,
            actual: $scaled,
            delta: EstimateBcMath::sub($scaled, $expected, EstimateBcMath::QUANTITY_PRECISION),
            nonReaskable: true,
        );
    }

    /** @return list<numeric-string> */
    private function allVolumes(): array
    {
        if ($this->allVolumes === null) {
            $this->allVolumes = array_merge(...array_column($this->byUnit, 'volumes'));
            if (count($this->byUnit) > 1) {
                self::sortVolumes($this->allVolumes);
            }
        }

        return $this->allVolumes;
    }

    /** @param  list<numeric-string>  $volumes */
    private static function sortVolumes(array &$volumes): void
    {
        if (count($volumes) > 1) {
            usort($volumes, static fn (string $a, string $b): int => bccomp($a, $b, EstimateBcMath::INTERMEDIATE_SCALE));
        }
    }

    /**
     * Сортировка и выбор половины сохраняют точность произведения. До семи знаков
     * усекается только разность при проверке допуска, в том числе вблизи нуля.
     *
     * @param  list<numeric-string>  $volumes
     * @param  numeric-string  $target
     * @param  numeric-string  $tolerance
     */
    private static function contains(array $volumes, string $target, string $tolerance): bool
    {
        $low = 0;
        $high = count($volumes) - 1;
        while ($low <= $high) {
            $mid = intdiv($low + $high, 2);
            $volume = $volumes[$mid] ?? throw new \LogicException('Binary search index out of bounds.');
            if (EstimateBcMath::withinTolerance($target, $volume, $tolerance, EstimateBcMath::QUANTITY_PRECISION)) {
                return true;
            }
            if (bccomp($volume, $target, EstimateBcMath::INTERMEDIATE_SCALE) < 0) {
                $low = $mid + 1;
            } else {
                $high = $mid - 1;
            }
        }

        return false;
    }
}
