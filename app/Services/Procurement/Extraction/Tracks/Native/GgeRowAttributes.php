<?php

declare(strict_types=1);

namespace App\Services\Procurement\Extraction\Tracks\Native;

use App\Dto\Procurement\Ai\Execution\CanonicalEstimateDocument;
use App\Services\Procurement\Extraction\Tracks\TrackMetadata;

final readonly class GgeRowAttributes
{
    /**
     * Extracts structured and raw per-row attributes (MarketAnalysis offers, supplier info,
     * VAT price variants, and unrecognized XML fields) keyed by canonical `source_location`
     * so `CanonicalEstimateDocument` persists them in `prc_estimate_items.attributes`.
     *
     * @return array<string, array<string, mixed>>
     */
    public function extract(string $tool, string $json): array
    {
        if ($tool !== 'gge-xml-parser' || trim($json) === '') {
            return [];
        }

        try {
            $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return [];
        }

        if (! is_array($decoded)) {
            return [];
        }

        $payload = TrackMetadata::toStringMap($decoded);
        $family = is_string($payload['schema_family'] ?? null) ? $payload['schema_family'] : 'gge_unknown';
        $rawItems = is_array($payload['items'] ?? null) ? $payload['items'] : [];
        $attributesByLocation = [];

        foreach ($rawItems as $itemIdx => $rawItem) {
            if (! is_array($rawItem)) {
                continue;
            }
            $item = TrackMetadata::toStringMap($rawItem);
            $rowAttrs = [];

            if ($family === 'gge_market_analysis') {
                foreach (['supplier_name', 'inn', 'kpp', 'offer_date'] as $metaKey) {
                    if (is_string($item[$metaKey] ?? null) && trim($item[$metaKey]) !== '') {
                        $rowAttrs[$metaKey] = trim($item[$metaKey]);
                    }
                }
                if (is_int($item['winner_offer_index'] ?? null)) {
                    $rowAttrs['winner_offer_index'] = $item['winner_offer_index'];
                }

                $prices = [];
                foreach (['estimate_without_vat', 'offer_without_vat', 'offer_with_vat', 'price_cur', 'price_base'] as $priceKey) {
                    if (isset($item[$priceKey]) && is_scalar($item[$priceKey])) {
                        $rawPrice = trim((string) $item[$priceKey]);
                        if ($rawPrice !== '') {
                            $prices[$priceKey] = NativeDecimal::normalizeUnitRate($rawPrice) ?? $rawPrice;
                        }
                    }
                }
                if ($prices !== []) {
                    $rowAttrs['prices'] = $prices;
                }

                if (is_array($item['offers'] ?? null) && $item['offers'] !== []) {
                    $rowAttrs['offers'] = array_values($item['offers']);
                }
            }

            if (is_array($item['raw_fields'] ?? null) && $item['raw_fields'] !== []) {
                $rowAttrs['raw_fields'] = $item['raw_fields'];
            }

            if ($rowAttrs !== []) {
                $attributesByLocation["gge:item:{$itemIdx}"] = $rowAttrs;
            }
        }

        return $attributesByLocation;
    }
}
