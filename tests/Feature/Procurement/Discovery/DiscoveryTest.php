<?php

declare(strict_types=1);

use App\Models\Procurement\Discovery\Analysis;
use App\Services\Procurement\Discovery\Execution\FixtureTransport;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Runner;
use App\Services\Procurement\Discovery\Execution\RunRequest;
use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

test('в Discovery нет внешних FK, TTL и таблиц графа', function (): void {
    expect(DB::scalar(<<<'SQL'
        SELECT count(*) FROM pg_constraint c
        JOIN pg_class source ON source.oid=c.conrelid JOIN pg_class target ON target.oid=c.confrelid
        WHERE c.contype='f' AND source.relnamespace<>target.relnamespace
          AND 'discovery'::regnamespace IN (source.relnamespace,target.relnamespace)
        SQL))->toBe(0);
    $columns = DB::table('information_schema.columns')->where('table_schema', 'discovery');
    expect((clone $columns)->where('table_name', 'analyses')->where('column_name', 'clean_result')->value('data_type'))->toBe('jsonb')
        ->and((clone $columns)->whereIn('table_name', ['nodes', 'edges'])->exists())->toBeFalse()
        ->and((clone $columns)->whereIn('column_name', ['expires_at', 'purge_at', 'ttl'])->exists())->toBeFalse()
        ->and(DB::table('discovery.policy')->count())->toBe(1);
    DB::table('discovery.purge_log')->insert(['command_id' => (string) Str::uuid(), 'ordinal' => 1, 'target_ids' => '[]', 'actor_id' => 5,
        'reason' => 'Тест', 'manifest_hash' => hash('sha256', '[]'), 'outcome' => 'preview', 'bytes' => 0]);
    expect(DB::table('discovery.purge_log')->where('outcome', 'preview')->exists())->toBeTrue();
});

// Transaction-local source tables exercise the real PostgreSQL query without changing the product catalog.
function discoverySources(): void
{
    DB::unprepared(<<<'SQL'
        CREATE TEMP TABLE prc_platforms(id bigint,is_public boolean) ON COMMIT DROP;
        CREATE TEMP TABLE prc_procurements(id bigint,platform_id bigint,published_at timestamptz) ON COMMIT DROP;
        CREATE TEMP TABLE prc_procurement_documents(procurement_id bigint,document_id bigint,removed_at timestamptz) ON COMMIT DROP;
        CREATE TEMP TABLE prc_documents(id bigint,platform_id bigint,current_version_id bigint,removed_at timestamptz,status text,parent_document_id bigint) ON COMMIT DROP;
        CREATE TEMP TABLE prc_document_versions(id bigint,document_id bigint,content_hash bytea,size_bytes bigint,filename text,extension text,mime text,parent_version_id bigint) ON COMMIT DROP;
        CREATE TEMP TABLE prc_document_representations(id bigint,document_version_id bigint,kind text,blob_id uuid,range_key text,coverage_manifest jsonb,size_bytes bigint,disk text,storage_path text,content_hash bytea) ON COMMIT DROP;
        CREATE TEMP TABLE prc_document_blobs(id uuid,deletion_marked_at timestamptz,disk text,object_key text,size_bytes bigint,content_hash bytea) ON COMMIT DROP;
        CREATE TEMP TABLE prc_ai_analyses(document_version_id bigint,document_type text,step text,superseded_at timestamptz) ON COMMIT DROP;
        CREATE TEMP TABLE prc_control_scopes(scope_key text,desired_mode text) ON COMMIT DROP;
        INSERT INTO pg_temp.prc_control_scopes SELECT unnest(ARRAY['system','documents','documents:stage:screening','documents:stage:extraction']),'enabled';
        INSERT INTO pg_temp.prc_platforms VALUES (1,true),(2,false);
        INSERT INTO pg_temp.prc_procurements VALUES
           (1,1,'2025-01-01 00:00:00+00'),(2,1,'2026-01-01 00:00:00+00'),(3,1,'2025-12-31 23:59:59+00'),(4,2,'2026-06-01 00:00:00+00');
        INSERT INTO pg_temp.prc_procurement_documents VALUES(1,1,null),(1,2,null),(1,3,null),(2,4,null),(3,1,null),(4,5,null),(2,2,now());
        INSERT INTO pg_temp.prc_documents SELECT i,CASE WHEN i=5 THEN 2 ELSE 1 END,i,null,'prepared',null FROM generate_series(1,5) i;
        INSERT INTO pg_temp.prc_document_versions SELECT i,i,sha256((CASE WHEN i=4 THEN 1 ELSE i END)::text::bytea),100,
            CASE i WHEN 2 THEN 'Заявка' ELSE 'Спецификация' END,'docx','word',null FROM generate_series(1,5) i;
        SQL);
}

function discoveryRepresentation(int $id, string $label): void
{
    $key = "discovery/$id.txt";
    $content = "[discovery-fixture] $label\nИванов Иван Иванович";
    Storage::disk('local')->put($key, $content);
    $blob = (string) Str::uuid();
    DB::insert("INSERT INTO pg_temp.prc_document_blobs VALUES (?,NULL,'local',?,?,decode(?,'hex'))",
        [$blob, $key, strlen($content), hash('sha256', $content)]);
    DB::insert("INSERT INTO pg_temp.prc_document_representations SELECT ?,?,'text',id,'complete',?::jsonb,size_bytes,disk,object_key,content_hash
        FROM pg_temp.prc_document_blobs WHERE id=?", [$id, $id, '{"complete":true,"missing":[]}', $blob]);
}

test('отбор ограничен годом публикации и двумя версиями на закупку, M:N не дублирует версии', function (): void {
    discoverySources();
    $catalog = new Catalog;
    $selection = $catalog->sample(2025, 42, 20, false);
    expect($selection['read'])->toBe(2)->and(array_column($selection['picks'], 'procurements', 'version')[1])->toBe([1, 3])
        ->and(array_column($catalog->sample(2026, 42, 20, false)['picks'], 'version'))->toBe([4]);
});

test('выключенный флаг, dry-run, цель, идемпотентность и межгодовая история', function (): void {
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Ведомость материалов');
    discoveryRepresentation(2, 'Ведомость потребности в материалах');
    discoveryRepresentation(4, 'Ведомость материалов');
    $runner = app(Runner::class);
    $request = new RunRequest((string) Str::uuid(), 2025, 42, 20, 'more', 'types', 2);
    $flag = getenv('DOCUMENT_DISCOVERY_ENABLED');
    $actor = getenv('DOCUMENT_DISCOVERY_ACTOR_ID');
    try {
        putenv('DOCUMENT_DISCOVERY_ENABLED=0');
        expect(fn () => $runner->start($request, true))->toThrow(DomainException::class, 'discovery_disabled');
        putenv('DOCUMENT_DISCOVERY_ENABLED=1');
        putenv('DOCUMENT_DISCOVERY_ACTOR_ID=42');
        expect($runner->start($request, true)['candidates'])->toHaveCount(2)
            ->and(DB::table('discovery.runs')->count())->toBe(0);
        $report = $runner->start($request, false);
        expect($report['progress']['types'])->toHaveCount(1)
            ->and($report['stop_reason'])->toBe('pool_exhausted')
            ->and($runner->resume($report['run']))->toEqual($report)
            ->and($runner->start($request, false))->toEqual($report)
            ->and(DB::table('discovery.calls')->count())->toBe(2)
            ->and(DB::table('discovery.mentions')->where('novelty', 'probable_alias')->count())->toBe(1)
            ->and(Taxonomy::load($report['run'])->prompt('')['dictionary'])->toHaveCount(1)
            ->and(Analysis::query()->count())->toBe(2)
            ->and((new Catalog)->sample(2026, 43, 20, false)['picks'])->toBe([]);
    } finally {
        putenv($flag === false ? 'DOCUMENT_DISCOVERY_ENABLED' : "DOCUMENT_DISCOVERY_ENABLED=$flag");
        putenv($actor === false ? 'DOCUMENT_DISCOVERY_ACTOR_ID' : "DOCUMENT_DISCOVERY_ACTOR_ID=$actor");
    }
});

test('повтор после потери квитанции сохраняет лимит, аренду и привязку версии', function (bool $changeVersion): void {
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Ведомость материалов');
    discoveryRepresentation(2, 'Чертёж');
    $flag = getenv('DOCUMENT_DISCOVERY_ENABLED');
    $actor = getenv('DOCUMENT_DISCOVERY_ACTOR_ID');
    try {
        putenv('DOCUMENT_DISCOVERY_ENABLED=1');
        putenv('DOCUMENT_DISCOVERY_ACTOR_ID=42');
        $request = new RunRequest((string) Str::uuid(), 2025, 42, 20, 'more', 'documents', 1);
        $runner = app(Runner::class);
        $fault = new class extends FixtureTransport
        {
            public function receipt(string $key, string $text, array $policy): Receipt
            {
                parent::receipt($key, $text, $policy);
                throw new RuntimeException('worker_lost');
            }
        };
        $worker = app()->makeWith(Runner::class, ['transport' => $fault]);
        expect(fn () => $worker->start($request, false))->toThrow(RuntimeException::class, 'worker_lost')
            ->and(fn () => $runner->start($request, false))->toThrow(DomainException::class, 'busy');
        if ($changeVersion) {
            DB::statement('UPDATE pg_temp.prc_documents SET current_version_id=NULL WHERE id IN (SELECT (scope->>\'document\')::bigint FROM discovery.jobs)');
        }
        DB::statement("UPDATE discovery.jobs SET lease_until=clock_timestamp()-interval '1 second' WHERE state='awaiting_receipt'");
        $result = $runner->start($request, false);
        expect($result['stop_reason'])->toBe('goal_reached')
            ->and($result['progress']['documents'])->toHaveCount(1)
            ->and($result['progress']['calls'])->toBe($changeVersion ? 2 : 1)
            ->and(DB::table('discovery.calls')->where('outcome', 'accepted')->count())->toBe(1)
            ->and(DB::table('discovery.calls')->where('outcome', 'invalid')->count())->toBe($changeVersion ? 1 : 0)
            ->and(Analysis::query()->count())->toBe(1);
    } finally {
        putenv($flag === false ? 'DOCUMENT_DISCOVERY_ENABLED' : "DOCUMENT_DISCOVERY_ENABLED=$flag");
        putenv($actor === false ? 'DOCUMENT_DISCOVERY_ACTOR_ID' : "DOCUMENT_DISCOVERY_ACTOR_ID=$actor");
    }
})->with([false, true]);

test('исключение переносится только при полном покрытии и подтверждении, оспаривание возвращает версию', function (): void {
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Протокол');
    $flag = getenv('DOCUMENT_DISCOVERY_ENABLED');
    $actor = getenv('DOCUMENT_DISCOVERY_ACTOR_ID');
    try {
        putenv('DOCUMENT_DISCOVERY_ENABLED=1');
        putenv('DOCUMENT_DISCOVERY_ACTOR_ID=42');
        $runner = app(Runner::class);
        $initial = $runner->start(new RunRequest((string) Str::uuid(), 2025, 42, 20, 'more', 'types', 1), false);
        expect($initial['stop_reason'])->toBe('goal_reached')->and($initial['progress']['calls'])->toBe(1);
        DB::table('discovery.terms')->where('label', 'Протокол')->update(['status' => 'ignored_forever']);
        discoveryRepresentation(2, "Протокол\nСостав комиссии | Решение");
        $runner->start(new RunRequest((string) Str::uuid(), 2025, 42, 20), false);
        $analysis = DB::table('discovery.analyses')->where('document_version_id', 2);
        $sample = fn () => array_column((new Catalog)->sample(2025, 42, 20, false)['picks'], 'version');
        expect($analysis->value('review_state'))->toBe('pending')
            ->and(DB::scalar("SELECT clean_result#>>'{evidence,quote}' FROM discovery.analyses WHERE document_version_id=2"))->toBe('Протокол')
            ->and($sample())->toBe([2]);
        $analysis->update(['review_state' => 'verified']);
        expect($sample())->toBe([]);
        $analysis->update(['review_state' => 'disputed']);
        expect($sample())->toBe([2]);
    } finally {
        putenv($flag === false ? 'DOCUMENT_DISCOVERY_ENABLED' : "DOCUMENT_DISCOVERY_ENABLED=$flag");
        putenv($actor === false ? 'DOCUMENT_DISCOVERY_ACTOR_ID' : "DOCUMENT_DISCOVERY_ACTOR_ID=$actor");
    }
});
