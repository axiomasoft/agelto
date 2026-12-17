<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Orchestration\Repair;

use App\Dto\Procurement\Ai\Extraction\RepairDeclined;
use App\Dto\Procurement\Ai\Verification\SectionRepairTarget;
use App\Dto\Procurement\Process\Outcomes\WorkCheckpointEnvelope;
use App\Dto\Procurement\Process\Primitives\ContentHash;
use App\Dto\Procurement\Process\Provider\NoProviderRecovery;
use App\Enums\Procurement\Process\Outcomes\ProviderRecoveryMode;
use App\Services\Procurement\Extraction\Orchestration\AttachedSliceMerger;
use ControLlm\Application\Schema\CanonicalJson;
use ControLlm\Errors\OperationDenied;
use Throwable;

/** The repair may change only the authorized pages. Metadata and coverage stay immutable. */
final class AssembledRepairGuard
{
    /** Финализатор дополнительно проверяет отсутствие отправки в журнале под блокировкой. */
    public static function declineBeforeSend(?ContentHash $repairKey, ?WorkCheckpointEnvelope $checkpoint, Throwable $failure): ?RepairDeclined
    {
        if ($repairKey === null || ! $failure instanceof OperationDenied
            || ! self::hasNoUnresolvedSend($checkpoint)
            || ! in_array($failure->getMessage(), RepairDeclined::REASONS, true)) {
            return null;
        }

        return new RepairDeclined($repairKey, $failure->getMessage());
    }

    public static function hasNoUnresolvedSend(?WorkCheckpointEnvelope $checkpoint): bool
    {
        if ($checkpoint === null) {
            return true;
        }
        $plan = $checkpoint->providerRecoveryPlan;

        return $plan instanceof NoProviderRecovery || $plan->mode === ProviderRecoveryMode::KnownRetryEligible;
    }

    /** @param array<string,mixed> $payload
     * @param  array<string,int>  $anchors
     */
    public static function preservesOutsidePages(string $base, string $next, array $payload, array $anchors = [], bool $byRow = false): bool
    {
        $targets = $payload['targets'] ?? null;
        if (! is_array($targets) || $targets === []) {
            return false;
        }
        $ranges = $indexes = [];
        foreach ($targets as $target) {
            if ($byRow && is_array($target) && is_array($target['anomalous_row_indexes'] ?? null)) {
                foreach ($target['anomalous_row_indexes'] as $index) {
                    if (is_int($index)) {
                        $indexes[$index] = true;
                    }
                }

                continue;
            }
            if (! is_array($target) || ($range = SectionRepairTarget::resolveZeroBasedPageRange(CanonicalJson::decodeAssocObject(CanonicalJson::encode($target)))) === null) {
                return false;
            }
            $ranges[] = $range;
        }
        $outside = static function (string $json) use ($ranges, $anchors, $indexes): string {
            $data = CanonicalJson::decodeAssocObject($json);
            foreach (['rows', 'totals'] as $field) {
                $items = $data[$field] ?? null;
                if (! is_array($items)) {
                    throw new \InvalidArgumentException('Malformed extraction output.');
                }
                $data[$field] = [];
                foreach ($items as $item) {
                    if (! is_array($item)) {
                        throw new \InvalidArgumentException('Malformed repair row.');
                    }
                    if ($field === 'rows' && is_array($item['row'] ?? null) && is_int($item['row']['row_index'] ?? null)
                        && isset($indexes[$item['row']['row_index']])) {
                        continue;
                    }
                    $page = is_string($item['source_anchor'] ?? null) ? ($anchors[$item['source_anchor']] ?? null) : null;
                    if (is_string($item['source_location'] ?? null)) {
                        [$oneBased] = (new AttachedSliceMerger)->coordinate($item['source_location']);
                        $page = $oneBased - 1;
                    }
                    foreach ($ranges as $range) {
                        if (is_int($page) && $page >= $range->start && $page < $range->end) {
                            continue 2;
                        }
                    }
                    $data[$field][] = $item;
                }
            }

            return CanonicalJson::encode($data);
        };

        return $outside($base) === $outside($next);
    }
}
