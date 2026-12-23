<?php

declare(strict_types=1);

namespace App\Services\Procurement\Intelligence\Regions;

use App\Repositories\Procurement\Intelligence\Regions\RegionPlanRepository;
use App\Repositories\Procurement\Intelligence\Search\IntelTakedownRepository;
use App\Services\Procurement\Intelligence\Ir\DocumentIrProof;

final readonly class RegionInput
{
    public function __construct(
        private RegionPlanRepository $plans,
        private DocumentIrProof $proof,
        private RegionPlanner $planner,
    ) {}

    public function text(string $run): ?string
    {
        $row = $this->plans->forChild($run);
        if ($row === null || $row->int('input_bytes') > 262144
            || app(IntelTakedownRepository::class)->isTakedownActive($row->nullableInt('procurement_id'), $row->int('document_version_id'))) {
            return null;
        }
        $ir = $this->proof->verifiedEnvelope($row->int('document_version_id'), $row->string('source_hash'), $row->string('prepared_hash'));
        if ($ir === null || ($ir->meta['gaps'] ?? null) !== [] || hash('sha256', $ir->toCanonicalJson()) !== $row->string('ir_hash')) {
            return null;
        }
        foreach ($this->planner->plan($ir) as $region) {
            if ($region['analyzer'] === $row->string('analyzer') && strlen($region['text']) === $row->int('input_bytes')
                && hash('sha256', $region['text']) === $row->string('input_hash')
                && json_decode($row->string('addresses'), true, flags: JSON_THROW_ON_ERROR) === $region['addresses']) {
                return $region['text'];
            }
        }

        return null;
    }
}
