<?php

declare(strict_types=1);

use App\Filament\Resources\Procurement\Discovery\Pages\ListAnalyses;
use App\Filament\Resources\Procurement\Discovery\Pages\ListTypes;
use App\Guards\Admin\Roles\SuperAdminRole;
use App\Models\Procurement\Discovery\Analysis;
use App\Models\User;
use App\Services\Procurement\Discovery\AgentHub\AgentHubTransport;
use App\Services\Procurement\Discovery\AgentHub\Gateway;
use App\Services\Procurement\Discovery\Execution\Capture;
use App\Services\Procurement\Discovery\Execution\FixtureTransport;
use App\Services\Procurement\Discovery\Execution\MissingReceipt;
use App\Services\Procurement\Discovery\Execution\Receipt;
use App\Services\Procurement\Discovery\Execution\Runner;
use App\Services\Procurement\Discovery\Execution\RunRequest;
use App\Services\Procurement\Discovery\Execution\Work;
use App\Services\Procurement\Discovery\Operator\AbandonCall;
use App\Services\Procurement\Discovery\Operator\Access;
use App\Services\Procurement\Discovery\Operator\Decision;
use App\Services\Procurement\Discovery\Operator\ManualQueue;
use App\Services\Procurement\Discovery\Sampling\Catalog;
use App\Services\Procurement\Discovery\Taxonomy\Taxonomy;
use App\Support\Database\SqlRow;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

use function Pest\Laravel\actingAs;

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
        ALTER TABLE pg_temp.prc_procurements ADD COLUMN registry_id bigint DEFAULT 1;
        CREATE TEMP TABLE prc_registries(id bigint,platform_id bigint) ON COMMIT DROP;
        INSERT INTO pg_temp.prc_registries VALUES(1,1);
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
    config(['discovery.enabled' => false]);
    expect(fn () => $runner->start($request, true))->toThrow(DomainException::class, 'discovery_disabled');
    config(['discovery.enabled' => true]);
    discoveryActor();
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
});

test('повтор после потери квитанции сохраняет лимит, аренду и привязку версии', function (bool $changeVersion): void {
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Ведомость материалов');
    discoveryRepresentation(2, 'Чертёж');
    config(['discovery.enabled' => true]);
    discoveryActor();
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
})->with([false, true]);

test('исключение переносится только при полном покрытии и подтверждении, оспаривание возвращает версию', function (): void {
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Протокол');
    config(['discovery.enabled' => true]);
    discoveryActor();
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
    $record = Access::analyses()->where('discovery.analyses.document_version_id', 2)->sole();
    Livewire::test(ListAnalyses::class)->callTableAction('verified', $record, ['reason' => 'Сверено'])->assertHasNoTableActionErrors();
    expect($sample())->toBe([]);
    Livewire::test(ListAnalyses::class)->callTableAction('disputed', $record, ['reason' => 'Ошибка'])->assertHasNoTableActionErrors();
    expect($sample())->toBe([2]);
});

function discoveryOperator(): User
{
    discoverySources();
    Storage::fake('local');
    discoveryRepresentation(1, 'Ведомость материалов');

    return discoveryActor();
}

function discoveryActor(): User
{
    $operator = User::factory()->create();
    $operator->assignRole(SuperAdminRole::class);
    auth()->setUser($operator);
    config(['discovery.enabled' => true, 'discovery.actor_id' => $operator->id]);

    return $operator;
}

test('Filament группирует доступные версии, показывает цитаты и журналирует решения оператора', function (): void {
    $operator = discoveryOperator();
    app(Runner::class)->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false);
    $term = ListTypes::types()->sole();
    $row = SqlRow::from((object) $term->getAttributes());
    expect($row->int('versions'))->toBe(1)->and($row->int('purchases'))->toBe(2)->and($row->int('hashes'))->toBe(1);
    Livewire::test(ListAnalyses::class)->searchTable('Спецификация')->assertSee('Ведомость материалов')
        ->searchTable('материалов')->assertSee('Ведомость материалов')
        ->mountTableAction('evidence', $row->string('example'))->assertMountedActionModalSee(['f1', 'nodes', 'Ведомость материалов']);
    $page = Livewire::test(ListTypes::class)->filterTable('once')->assertCanSeeTableRecords([$term]);
    $page->callTableAction('confirm', $term, ['reason' => 'Цитата сверена'])->assertHasNoTableActionErrors();
    $page->callTableAction('propose', $term, ['reason' => 'Подходит', 'analyzer' => 'tech_spec'])->assertHasNoTableActionErrors();
    $page->callTableAction('ignored_forever', $term, ['reason' => 'Другой класс'])->assertHasNoTableActionErrors();
    expect(DB::table('discovery.decisions')->where('actor_id', $operator->id)->count())->toBe(3)
        ->and(DB::table('discovery.policy')->value('revision'))->toBe(4)
        ->and(DB::scalar("SELECT new_state->>'matcher' FROM discovery.decisions WHERE revision=3"))->toBe('tech_spec')
        ->and(DB::table('discovery.blacklist')->where('id', $term->id)->exists())->toBeTrue();
});

test('прямой вызов проверяет полномочия, видимость, повтор команды и устаревшую ревизию', function (): void {
    $operator = discoveryOperator();
    app(Runner::class)->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false);
    $term = ListTypes::types()->sole();
    $row = SqlRow::from((object) $term->getAttributes());
    $command = (string) Str::uuid();
    $confirm = new Decision($command, $row->string('example'), $term->id, 1, 'confirm', 'Сверено');
    $guest = User::factory()->create();
    actingAs($guest);
    config(['discovery.actor_id' => $guest->id]);
    expect(fn () => app(Runner::class)->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false))
        ->toThrow(DomainException::class, 'discovery_unauthorized');
    expect(fn () => $confirm->apply())->toThrow(HttpException::class)
        ->and(fn () => app(ManualQueue::class)->enqueue($command, 1, hash('sha256', '1'), 'Тест'))->toThrow(HttpException::class);
    Livewire::test(ListAnalyses::class)->assertForbidden();
    actingAs($operator);
    $confirm->apply();
    $confirm->apply();
    expect(fn () => (new Decision($command, $row->string('example'), $term->id, 1, 'ignored_forever', 'Сверено'))->apply())->toThrow(DomainException::class, 'command_conflict')
        ->and(fn () => (new Decision((string) Str::uuid(), $row->string('example'), $term->id, 1, 'confirm', 'Ещё'))->apply())->toThrow(DomainException::class, 'stale_term')
        ->and(DB::table('discovery.decisions')->count())->toBe(1);
    DB::statement('UPDATE pg_temp.prc_platforms SET is_public=false');
    expect(Access::analyses()->count())->toBe(0)->and(ListTypes::types()->count())->toBe(0)
        ->and(fn () => $confirm->apply())->toThrow(HttpException::class);
    config(['discovery.enabled' => false]);
    Livewire::test(ListTypes::class)->assertForbidden();
});

test('ручная заявка без HTTP-вызова закрепляет ровно одну версию до запуска CLI', function (): void {
    discoveryOperator();
    $command = (string) Str::uuid();
    $hash = hash('sha256', '1');
    $queue = app(ManualQueue::class);
    expect(fn () => $queue->enqueue($command, 1, 'wrong', 'Тест'))->toThrow(DomainException::class, 'version_changed')
        ->and(fn () => $queue->enqueue($command, 5, $hash, 'Тест'))->toThrow(HttpException::class)
        ->and(fn () => $queue->enqueue($command, 2, hash('sha256', '2'), 'Тест'))->toThrow(DomainException::class, 'source_unavailable');
    Livewire::test(ListAnalyses::class)->callAction('submitDiscovery', [
        'command' => $command, 'version' => '1:'.$hash, 'reason' => 'Тест', 'cost' => true,
    ])->assertHasNoActionErrors();
    Livewire::test(ListAnalyses::class)->mountAction('requests')->assertMountedActionModalSee(['Ожидает в очереди', 'Спецификация']);
    $run = DB::table('discovery.runs')->sole();
    expect($queue->enqueue($command, 1, $hash, 'Тест'))->toBe($run->id)
        ->and(DB::table('discovery.calls')->count())->toBe(0)
        ->and(DB::table('discovery.jobs')->sole()->state)->toBe('queued');
    DB::statement("UPDATE pg_temp.prc_control_scopes SET desired_mode='paused' WHERE scope_key='documents'");
    expect(fn () => $queue->drain(1))->toThrow(DomainException::class, 'discovery_paused');
    DB::statement("UPDATE pg_temp.prc_control_scopes SET desired_mode='enabled'");
    expect(Artisan::call('documents:discover', ['--drain-manual' => true, '--limit' => 1]))->toBe(0);
    Livewire::test(ListAnalyses::class)->mountAction('requests')->assertMountedActionModalSee(['Готово', 'Спецификация']);
    expect(DB::table('discovery.calls')->sole()->target)->toBe('fixture/1')
        ->and(Access::analyses()->sole()->getAttribute('document_version_id'))->toBe(1)
        ->and($queue->enqueue((string) Str::uuid(), 1, $hash, 'Повтор'))->toBe($run->id)
        ->and($queue->drain(1))->toBe([]);
});

test('квота проверяется перед резервом и блокирует отправку без удаления истории', function (): void {
    discoveryOperator();
    config(['discovery.storage_bytes' => 1]);
    expect(fn () => app(Runner::class)->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false))
        ->toThrow(DomainException::class, 'storage_quota_exceeded')
        ->and(DB::table('discovery.calls')->count())->toBe(0)
        ->and(DB::table('discovery.runs')->count())->toBe(1);
});

test('поиск по цитате узла и полному артикулу доступен после проверки ответа AgentHub', function (): void {
    discoverySources();
    discoveryActor();
    Storage::fake('local');
    discoveryRepresentation(1, "Требования\nНужен цемент марки AB-501");
    $target = (string) Str::uuid();
    config(['discovery.agenthub_target' => $target]);
    $fake = new class implements Gateway
    {
        public function generate(string $target, string $key, string $payload): Receipt
        {
            $call = DB::table('discovery.calls')->where('request_key', $key)->sole();
            expect($call->target)->toBe('agenthub/'.$target)
                ->and($call->payload_hash)->toBe(hash('sha256', $payload))
                ->and($call->outcome)->toBe('reserved')
                ->and($payload)->not->toContain('Иванов');

            return new Receipt($key, <<<'JSON'
                {"schema":"document-discovery/1","outcome":"found","summary":"Материалы","excluded_code":null,"evidence":null,
                "terms":[{"kind":"type","code":null,"label":"Требования","confidence":1,"reason":"Заголовок","evidence":{"fragment":"f1","quote":"Требования"}}],
                "nodes":[{"id":"m1","kind":"material","label":"Сырьё","role":"required","quantity":null,"unit":null,"confidence":1,
                    "evidence":{"fragment":"f1","quote":"Нужен цемент марки AB-501"}}],"edges":[]}
                JSON, 35, 44, 'fake/receipt');
        }
    };
    $runner = app()->makeWith(Runner::class, ['transport' => new AgentHubTransport($fake)]);
    $runner->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false);
    $analysis = Access::analyses()->sole();
    expect(DB::table('discovery.calls')->sole()->receipt_ref)->toBe('fake/receipt');
    Livewire::test(ListAnalyses::class)->searchTable('цемент')->assertCanSeeTableRecords([$analysis])
        ->searchTable('AB-50')->assertCanNotSeeTableRecords([$analysis])
        ->searchTable('ab-501')->assertCanSeeTableRecords([$analysis])
        ->mountTableAction('evidence', $analysis)->assertMountedActionModalSee(['m1', 'Нужен цемент марки AB-501']);
});

test('после dispatch восстановление читает квитанцию без повторной отправки и расхода', function (bool $lost): void {
    discoveryOperator();
    $transport = new class extends FixtureTransport
    {
        public int $submits = 0;

        public function receipt(string $key, string $text, array $policy): Receipt
        {
            $this->submits++;
            throw new DomainException('timeout');
        }
    };
    $capture = new class implements Capture
    {
        public int $reads = 0;

        public bool $missing = false;

        public function fetch(Work $work): Receipt|MissingReceipt
        {
            $this->reads++;

            return $this->missing ? MissingReceipt::NotFound : (new FixtureTransport)->fetch($work);
        }
    };
    $runner = app()->makeWith(Runner::class, compact('transport', 'capture'));
    $request = new RunRequest((string) Str::uuid(), 2025, 42, 1);
    expect(fn () => $runner->start($request, false))->toThrow(DomainException::class, 'timeout');
    $call = DB::table('discovery.calls')->sole();
    $id = DB::table('discovery.runs')->sole()->id;
    expect($call->outcome)->toBe('unknown')
        ->and(json_decode($call->usage, true)['dispatch_started_at'])->not->toBeNull()
        ->and(DB::scalar("SELECT lease_until>clock_timestamp()+interval '420 seconds' FROM discovery.jobs"))->toBeTrue()
        ->and(fn () => $runner->resume($id))->toThrow(DomainException::class, 'busy');
    $capture->missing = true;
    DB::statement("UPDATE discovery.jobs SET lease_until=clock_timestamp()-interval '1 second'");
    expect(fn () => $runner->resume($id))->toThrow(DomainException::class, 'unknown');
    $capture->missing = $lost;
    if ($lost) {
        DB::statement("UPDATE discovery.calls SET usage=usage || jsonb_build_object('resolve_by',clock_timestamp()-interval '1 second')");
    }
    DB::statement("UPDATE discovery.jobs SET lease_until=clock_timestamp()-interval '1 second'");
    $report = $runner->resume($id);
    expect($report['progress']['calls'])->toBe(1)
        ->and($report['stop_reason'])->toBe($lost ? 'lost' : 'limit_reached')
        ->and($runner->resume($id))->toEqual($report)
        ->and($transport->submits)->toBe(1)->and($capture->reads)->toBe(2)
        ->and(DB::table('discovery.calls')->sole()->request_key)->toBe($call->request_key)
        ->and(DB::table('discovery.calls')->sole()->outcome)->toBe($lost ? 'failed' : 'accepted')
        ->and(Analysis::query()->count())->toBe($lost ? 0 : 1);
})->with([false, true]);

test('действующий токен принимает позднюю квитанцию, вытесненный не меняет ни hash, ни usage', function (bool $takeover): void {
    discoveryOperator();
    $transport = new class($takeover) extends FixtureTransport
    {
        public function __construct(private bool $takeover) {}

        public function receipt(string $key, string $text, array $policy): Receipt
        {
            DB::statement("UPDATE discovery.jobs SET lease_until=clock_timestamp()-interval '1 second'");
            if ($this->takeover) {
                DB::statement('UPDATE discovery.jobs SET lease_token=gen_random_uuid()');
            }

            return parent::receipt($key, $text, $policy);
        }
    };
    $runner = app()->makeWith(Runner::class, compact('transport'));
    $start = fn () => $runner->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false);
    if ($takeover) {
        expect($start)->toThrow(DomainException::class, 'stale_lease');
        $call = DB::table('discovery.calls')->sole();
        expect($call->raw_hash)->toBeNull()->and($call->receipt_ref)->toBeNull()
            ->and(json_decode($call->usage, true))->not->toHaveKey('prompt_tokens')
            ->and(Analysis::query()->count())->toBe(0);
    } else {
        expect($start()['progress']['calls'])->toBe(1)->and(Analysis::query()->count())->toBe(1);
    }
})->with([false, true]);

test('удаление владельца сохраняет историю, только явное решение освобождает unknown', function (): void {
    $actor = discoveryOperator();
    $transport = new class extends FixtureTransport
    {
        public function receipt(string $key, string $text, array $policy): Receipt
        {
            throw new DomainException('timeout');
        }
    };
    $runner = app()->makeWith(Runner::class, compact('transport'));
    $request = new RunRequest((string) Str::uuid(), 2025, 42, 1);
    expect(fn () => $runner->start($request, false))->toThrow(DomainException::class, 'timeout');
    $actor->delete();
    $run = DB::table('discovery.runs')->sole();
    $call = DB::table('discovery.calls')->sole();
    expect($run->actor_id)->toBe($actor->id)->and($call->outcome)->toBe('unknown');
    $admin = discoveryActor();
    $resolve = fn () => app(AbandonCall::class)->apply($run->id, $call->request_key, 'Проверили квитанцию у провайдера');
    expect($resolve)->toThrow(DomainException::class, 'stale_resolution');
    DB::statement("UPDATE discovery.jobs SET lease_until=clock_timestamp()-interval '1 second'");
    auth()->setUser(User::factory()->create());
    expect($resolve)->toThrow(HttpException::class);
    auth()->setUser($admin);
    expect(fn () => app(AbandonCall::class)->apply($run->id, $call->request_key, 'Нет квитанции', confirmedNotFound: true))
        ->toThrow(DomainException::class, 'loss_not_established');
    $resolve();
    expect($resolve)->toThrow(DomainException::class, 'stale_resolution')
        ->and(json_decode(DB::table('discovery.calls')->sole()->usage, true))
        ->toMatchArray(['resolution' => 'abandoned', 'actor_id' => $admin->id])
        ->and(DB::table('discovery.runs')->sole()->status)->toBe('failed')
        ->and(Analysis::query()->count())->toBe(0);
    expect(app(Runner::class)->start(new RunRequest((string) Str::uuid(), 2025, 42, 1), false)['progress']['calls'])->toBe(1);
});

test('ручная очередь изолирует удалённого владельца до резерва и восстанавливает Auth', function (): void {
    $actor = discoveryOperator();
    $queue = app(ManualQueue::class);
    $first = $queue->enqueue((string) Str::uuid(), 1, hash('sha256', '1'), 'Первая');
    DB::table('discovery.runs')->where('id', $first)->update(['created_at' => now()->subMinute()]);
    $actor->delete();
    discoveryRepresentation(2, 'Чертёж');
    discoveryActor();
    $second = $queue->enqueue((string) Str::uuid(), 2, hash('sha256', '2'), 'Вторая');
    $previous = User::factory()->create();
    auth()->setUser($previous);
    $reports = $queue->drain(2);
    expect($reports[0])->toMatchArray(['run' => $first, 'stop_reason' => 'discovery_unauthorized'])
        ->and($reports[1]['run'])->toBe($second)
        ->and(DB::table('discovery.calls')->count())->toBe(1)
        ->and(DB::table('discovery.jobs')->where('run_id', $first)->value('state'))->toBe('failed')
        ->and(auth()->id())->toBe($previous->id);
});
