<?php

declare(strict_types=1);

namespace App\Repositories\Platforms\Eis;

use App\Dto\Platforms\Eis\EisDetailExtension;
use App\Models\Platforms\Eis\EisDetails;
use App\Repositories\Procurement\Process\Support\CallerTransaction;

final readonly class EisDetailStoreRepository
{
    public function write(int $procurementId, object $extension): void
    {
        CallerTransaction::require('EIS extension publication');
        $extension = $this->typed($extension);
        $attributes = array_filter([
            'ikz' => $extension->ikz, 'etp_number' => $extension->etpNumber, 'registry_guid' => $extension->registryGuid,
        ], static fn (?string $value): bool => $value !== null);
        $contact = array_filter(['name' => $extension->contactPersonName, 'email' => $extension->contactPersonEmail],
            static fn (?string $value): bool => $value !== null);
        $encodeJson = static fn (?array $value): ?string => $value === null
            ? null
            : json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        $commonAttributes = [
            'ikz_year' => $extension->ikzYear,
            'ikz_customer_code' => $extension->ikzCustomerCode,
            'ikz_plan_number' => $extension->ikzPlanNumber,
            'ikz_plangraph_number' => $extension->ikzPlangraphNumber,
            'ikz_okpd_class' => $extension->ikzOkpdClass,
            'ikz_okpd_subclass' => $extension->ikzOkpdSubclass,
            'ikz_okpd_group' => $extension->ikzOkpdGroup,
            'ikz_kvr' => $extension->ikzKvr,
            'etp_name' => $extension->etpName,
            'etp_url' => $extension->etpUrl,
            'contact_person' => $contact === [] ? null : json_encode($contact, JSON_THROW_ON_ERROR),
            'plan_graph_position' => $extension->planGraphPosition,
            'plan_graph_url' => $extension->planGraphUrl,
            'bid_security_required' => $extension->bidSecurityRequired,
            'bid_security_percent' => $extension->bidSecurityPercent,
            'bid_security_amount' => $extension->bidSecurityAmount,
            'performance_security_required' => $extension->performanceSecurityRequired,
            'performance_security_percent' => $extension->performanceSecurityPercent,
            'performance_security_amount' => $extension->performanceSecurityAmount,
            'is_smp_only' => $extension->isSmpOnly,
            'anti_dumping_applied' => $extension->antiDumpingApplied,
            'treasury_support' => $extension->treasurySupport,
            'advantages' => $encodeJson($extension->advantages),
            'national_regime' => $encodeJson($extension->nationalRegime),
            'participant_requirements' => $encodeJson($extension->participantRequirements),
            'execution_starts_at' => $extension->executionStartsAt,
            'execution_ends_at' => $extension->executionEndsAt,
            'print_form_urls' => $encodeJson($extension->printFormUrls),
        ];
        if ($extension->hasCommonInfo) {
            $attributes += $commonAttributes;
        } else {
            // Partial updates must never overwrite already populated fields with NULL.
            $attributes += array_filter($commonAttributes, static fn (mixed $value): bool => $value !== null);
        }
        if ($attributes === []) {
            return;
        }
        EisDetails::query()->upsert(
            [['procurement_id' => $procurementId, ...$attributes]],
            ['procurement_id'], array_keys($attributes),
        );
    }

    private function typed(object $extension): EisDetailExtension
    {
        if (! $extension instanceof EisDetailExtension) {
            throw new \InvalidArgumentException('Expected EIS detail extension.');
        }

        return $extension;
    }
}
