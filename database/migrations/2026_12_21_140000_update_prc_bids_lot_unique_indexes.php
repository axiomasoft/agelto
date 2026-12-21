<?php

declare(strict_types=1);

use App\Models\Procurement\Bid;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $table = $this->table();

        DB::statement('DROP INDEX IF EXISTS prc_bids_identified_participant_unique');
        DB::statement('DROP INDEX IF EXISTS prc_bids_anonymous_participant_unique');

        DB::statement(
            "CREATE UNIQUE INDEX prc_bids_identified_participant_unique ON {$table} (procurement_id, lot_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE organization_id IS NOT NULL",
        );

        DB::statement(
            "CREATE UNIQUE INDEX prc_bids_anonymous_participant_unique ON {$table} (procurement_id, lot_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE organization_id IS NULL AND participant_ordinal IS NOT NULL",
        );
    }

    public function down(): void
    {
        $table = $this->table();

        DB::statement('DROP INDEX IF EXISTS prc_bids_identified_participant_unique');
        DB::statement('DROP INDEX IF EXISTS prc_bids_anonymous_participant_unique');

        DB::statement(
            "CREATE UNIQUE INDEX prc_bids_identified_participant_unique ON {$table} (procurement_id, protocol_id, organization_id) NULLS NOT DISTINCT WHERE organization_id IS NOT NULL",
        );

        DB::statement(
            "CREATE UNIQUE INDEX prc_bids_anonymous_participant_unique ON {$table} (procurement_id, protocol_id, participant_ordinal) NULLS NOT DISTINCT WHERE organization_id IS NULL",
        );
    }

    private function table(): string
    {
        return (new Bid)->getTable();
    }
};
