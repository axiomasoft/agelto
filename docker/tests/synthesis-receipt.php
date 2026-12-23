<?php

declare(strict_types=1);

use App\Repositories\Procurement\Estimate\Publication\EstimatePublicationReceipt;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require 'vendor/autoload.php';
(require 'bootstrap/app.php')->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $failure): never {
    fwrite(STDERR, $failure::class.' '.$failure->getMessage().PHP_EOL);
    exit(1);
});
if (getenv('SYNTHESIS_FIXTURE') !== 'isolated' || ! is_file('/.dockerenv')
    || config('database.connections.pgsql.host') !== 'trial-pg'
    || DB::scalar('SELECT current_database()') !== 'synthesis_receipt') {
    throw new RuntimeException('Expected disposable receipt test.');
}

// Measure only the snapshot query on synthetic rows with the production item and resource types.
// Shadow the application tables for this transaction. No document or process is created.
DB::beginTransaction();
try {
    DB::unprepared(<<<'SQL'
        CREATE TEMP TABLE prc_analysis_run_states AS SELECT * FROM public.prc_analysis_run_states WITH NO DATA;
        CREATE TEMP TABLE prc_analysis_runs AS SELECT gen_random_uuid() AS id, 1 AS document_version_id,
            1 AS representation_id, 'ir'::bytea AS representation_hash, 'published' AS publication_status,
            'test'::bytea AS publication_digest;
        CREATE TEMP VIEW prc_document_representations AS SELECT 1 AS id, '{}'::jsonb AS meta;
        CREATE TEMP VIEW prc_estimates AS SELECT 1 AS id, id AS analysis_run_id FROM prc_analysis_runs;
        CREATE TEMP TABLE prc_estimate_items AS
            SELECT t.* FROM generate_series(1,10000) i CROSS JOIN LATERAL
            jsonb_populate_record(NULL::public.prc_estimate_items, jsonb_build_object(
                'id',i,'estimate_id',1,'row_index',i,'name','Работа '||i,'quantity',i/100.0,
                'unit','м','analysis_provenance',jsonb_build_object('source_anchor','page:0:line:'||i))) t;
        CREATE TEMP TABLE resources_fixture AS
            SELECT t.* FROM generate_series(1,20000) i CROSS JOIN LATERAL
            jsonb_populate_record(NULL::public.prc_estimate_resources, jsonb_build_object(
                'id',i,'item_id',(i+1)/2,'name','Материал '||i,'quantity',i/100.0,'price_curr',15.00)) t;
        CREATE TEMP VIEW prc_estimate_resources AS SELECT * FROM resources_fixture;
        ANALYZE prc_estimate_items;
        ANALYZE resources_fixture;
        SQL);
    $id = DB::scalar('SELECT id FROM prc_analysis_runs');
    $start = hrtime(true);
    EstimatePublicationReceipt::recordLocked($id);
    $write = (hrtime(true) - $start) / 1e6;
    $read = [];
    for ($i = 0; $i < 3; $i++) {
        $start = hrtime(true);
        if (! EstimatePublicationReceipt::matches($id)) {
            throw new RuntimeException('Unstable receipt.');
        }
        $read[] = (hrtime(true) - $start) / 1e6;
    }
    DB::statement('CREATE OR REPLACE TEMP VIEW prc_estimate_resources AS SELECT * FROM resources_fixture WHERE id < 20000');
    if (EstimatePublicationReceipt::matches($id)) {
        throw new RuntimeException('Missing last resource went undetected.');
    }
    echo json_encode(['items' => 10000, 'resources' => 20000, 'write_ms' => $write, 'read_ms' => $read,
        'payload_bytes' => DB::scalar('SELECT pg_column_size(payload) FROM prc_analysis_run_states')], JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    DB::rollBack();
}
