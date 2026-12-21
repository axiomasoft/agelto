<?php

declare(strict_types=1);

namespace App\Repositories\Procurement\Intelligence\Lots;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * Входная структура для идемпотентной записи профиля лота в `intel.intel_lot_profiles` (S11 §3 табл. 8).
 */
final readonly class LotProfileInput
{
    public const string SINGLE_PROCUREMENT_EXTERNAL_KEY = 'procurement:single';

    public string $inputSignatureHash;

    /**
     * @param  array<string, mixed>  $coverage
     * @param  array<string, mixed>  $summaryJson
     */
    public function __construct(
        public int $procurementId,
        public ?int $lotId,
        public string $lotExternalKey,
        public LotProfileBindingCode $binding,
        public ?int $lotNumber,
        public ?string $title,
        public ?string $initialPrice,
        public ?string $currency,
        public ?string $status,
        public ?string $okpd2Code,
        public DateTimeImmutable $observedAt,
        public array $coverage = [],
        public array $summaryJson = [],
        public ?int $primaryCategoryTermId = null,
        public ?int $tenantId = null,
        ?string $inputSignatureHash = null,
    ) {
        if ($procurementId <= 0) {
            throw new InvalidArgumentException('procurementId must be positive.');
        }
        if (trim($lotExternalKey) === '') {
            throw new InvalidArgumentException('lotExternalKey must not be empty.');
        }
        if ($binding === LotProfileBindingCode::ExplicitLot && ($lotId === null || $lotId <= 0)) {
            throw new InvalidArgumentException('ExplicitLot binding requires a positive lotId.');
        }
        if ($binding === LotProfileBindingCode::SingleProcurementScope && $lotId !== null) {
            throw new InvalidArgumentException('SingleProcurementScope binding requires lotId === null.');
        }

        if ($inputSignatureHash !== null) {
            if (preg_match('/^[0-9a-f]{64}$/D', $inputSignatureHash) !== 1) {
                throw new InvalidArgumentException('inputSignatureHash must be a 64-char lowercase hex SHA-256.');
            }
            $this->inputSignatureHash = $inputSignatureHash;
        } else {
            $this->inputSignatureHash = self::computeSignatureHash([
                'procurement_id' => $procurementId,
                'lot_id' => $lotId,
                'lot_external_key' => $lotExternalKey,
                'binding_id' => $binding->value,
                'tenant_id' => $tenantId,
                'lot_number' => $lotNumber,
                'title' => $title,
                'initial_price' => $initialPrice,
                'currency' => $currency,
                'status' => $status,
                'okpd2_code' => $okpd2Code,
                'primary_category_term_id' => $primaryCategoryTermId,
                'coverage' => $coverage,
                'summary_json' => $summaryJson,
            ]);
        }
    }

    public static function externalKeyForLot(int $lotNumber, ?string $lotGuid): string
    {
        $normalizedGuid = $lotGuid !== null ? trim($lotGuid) : '';

        return $normalizedGuid !== '' ? 'guid:'.$normalizedGuid : 'lot:'.$lotNumber;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private static function computeSignatureHash(array $payload): string
    {
        $canonical = self::canonicalize($payload);

        return hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }
        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }
}
