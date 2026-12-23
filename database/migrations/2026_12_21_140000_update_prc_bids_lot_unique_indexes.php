<?php

declare(strict_types=1);

use App\Models\Procurement\Bid;
use Database\Migrations\Support\ConcurrentIndexes;

require_once __DIR__.'/support/ConcurrentIndexes.php';

return new class extends ConcurrentIndexes
{
    protected function indexes(): array
    {
        $table = (new Bid)->getTable();

        return [
            'prc_bids_identified_participant_unique' => "{$table} (procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE organization_id IS NOT NULL",
            'prc_bids_anonymous_participant_unique' => "{$table} (procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE organization_id IS NULL AND participant_ordinal IS NOT NULL",
        ];
    }

    public function up(): void
    {
        $this->replaceIndexes($this->indexes(), unique: true);
    }

    public function down(): void
    {
        $table = (new Bid)->getTable();

        $this->replaceIndexes([
            'prc_bids_identified_participant_unique' => "{$table} (procurement_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE organization_id IS NOT NULL",
            'prc_bids_anonymous_participant_unique' => "{$table} (procurement_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE organization_id IS NULL",
        ], unique: true);
    }
};
