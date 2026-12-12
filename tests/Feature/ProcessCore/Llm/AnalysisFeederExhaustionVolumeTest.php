<?php

declare(strict_types=1);

use App\Dto\Procurement\Ai\Execution\PreparedAnalysisCandidate;
use App\Enums\Procurement\Process\Governance\ControlMode;
use App\Services\Procurement\Extraction\Contracts\AnalysisTargetSelector;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeeder;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeederBackoff;
use App\Services\Procurement\Extraction\Orchestration\SmartAnalysisTargetSelector;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use ControLlm\Application\Routing\SmartTargetResolver;
use ControLlm\Domain\Dto\Requests\PinnedLlmContext;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\ProcessCore\ExecutionFixtures;
use Tests\Support\ProcessCore\PageRuntimeFixtures;

pest()->group('analysis-execution', 'observability');

test('за час с тысячей готовых документов и выключенными аккаунтами фидер пишет менее мегабайта', function (): void {
    [$run, $documentId] = PageRuntimeFixtures::prepared();
    LlmAccount::query()->update(['status' => 'disabled']);

    // Reuse two canonical fixture blobs. Each pending document has its own version and complete representation.
    DB::transaction(function () use ($documentId, $run): void {
        DB::insert("INSERT INTO prc_documents (uuid,platform_id,title,status,head_generation)
            SELECT gen_random_uuid(),d.platform_id,'backlog-'||n,'prepared',2
            FROM prc_documents d CROSS JOIN generate_series(1,999) n WHERE d.id=?", [$documentId]);
        DB::insert('INSERT INTO prc_document_versions
            (document_id, revision_no, blob_id, first_seen_at, content_hash, size_bytes, filename, extension, mime, storage_path, disk, downloaded_at)
            SELECT d.id,1,v.blob_id,v.first_seen_at,v.content_hash,v.size_bytes,v.filename,v.extension,v.mime,v.storage_path,v.disk,v.downloaded_at
            FROM prc_documents d CROSS JOIN prc_document_versions v WHERE d.id<>? AND v.id=?', [$documentId, $run->documentVersionId]);
        DB::update('UPDATE prc_documents d SET current_version_id=v.id FROM prc_document_versions v WHERE v.document_id=d.id AND d.id<>?', [$documentId]);
        DB::insert('INSERT INTO prc_document_representations
            (document_version_id,kind,blob_id,preparation_recipe_hash,content_hash,range_key,tool_version,coverage_manifest,
                coverage_manifest_schema_version,storage_path,disk,size_bytes,mime,generated_at)
            SELECT v.id,r.kind,r.blob_id,r.preparation_recipe_hash,r.content_hash,r.range_key,r.tool_version,r.coverage_manifest,
                r.coverage_manifest_schema_version,r.storage_path,r.disk,r.size_bytes,r.mime,r.generated_at
            FROM prc_document_versions v CROSS JOIN prc_document_representations r WHERE v.id<>? AND r.id=?',
            [$run->documentVersionId, $run->representationId]);
    });
    expect(DB::table('prc_document_versions')->whereNull('current_analysis_run_id')->count())->toBe(1000)
        ->and(DB::table('prc_document_representations')->count())->toBe(1000);

    $directory = sys_get_temp_dir().'/agelto-feeder-'.bin2hex(random_bytes(12));
    File::makeDirectory($directory, 0700);
    $channels = ['alerts', 'process', 'network', 'system_warnings', 'system_errors'];
    config([
        'testing.log_root' => $directory,
        'services.telegram.bot_token' => null,
        'services.telegram.chat_id' => null,
        'cache.default' => 'array',
    ]);
    foreach ($channels as $channel) {
        config(["logging.channels.{$channel}.level" => 'debug']);
        Log::forgetChannel($channel);
    }
    $seconds = 0;
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('monotonicNs')->andReturnUsing(static function () use (&$seconds): int {
        return $seconds * 1_000_000_000;
    });
    app()->instance(AnalysisFeederBackoff::class, new AnalysisFeederBackoff($clock));
    $real = app(SmartAnalysisTargetSelector::class);
    $probes = [];
    $selector = Mockery::mock(AnalysisTargetSelector::class);
    $selector->allows('selectForDocument')->andReturnUsing(static function (PreparedAnalysisCandidate $candidate) use ($real, &$probes, &$seconds): PinnedLlmContext {
        $probes[] = $seconds;

        return $real->selectForDocument($candidate);
    });
    app()->instance(AnalysisTargetSelector::class, $selector);
    $feeder = app(AnalysisFeeder::class);
    $start = now()->startOfSecond();
    $created = 0;
    try {
        for ($seconds = 0; $seconds < 3600; $seconds++) {
            $this->travelTo($start->copy()->addSeconds($seconds));
            $created += $feeder->reconcile();
            // Fail fast if backoff regresses instead of running 3.6 million selector calls.
            expect(count($probes))->toBeLessThanOrEqual(1 + intdiv($seconds, 30));
        }
        expect($created)->toBe(0)->and(count($probes))->toBeGreaterThanOrEqual(60)
            ->and(DB::table('llm_provider_requests')->count())->toBe(0)
            ->and(DB::table('prc_analysis_runs')->count())->toBe(0)
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'open')->count())->toBe(1);
        foreach (array_slice($probes, 1) as $index => $probe) {
            expect($probe - $probes[$index])->toBeBetween(30, 60);
        }
        $bytes = 0;
        $logs = '';
        foreach (File::allFiles($directory) as $file) {
            $bytes += $file->getSize();
            $logs .= $file->getContents();
        }
        expect($bytes)->toBeGreaterThan(0)->toBeLessThan(1_000_000)
            ->and(substr_count($logs, 'process.analysis_feeder_skipped'))->toBe(8)
            ->and(substr_count($logs, 'PipelineAlert: Telegram канал не настроен'))->toBe(8)
            ->and($logs)->toContain('"route_denials":')->not->toContain('document_version_id');

        // A temporary routing outage must not leave the workers permanently disabled.
        $stages = DB::table('prc_control_scopes')->whereIn('scope_key', ['documents:stage:screening', 'documents:stage:extraction']);
        expect((clone $stages)->where('desired_mode', 'enabled')->count())->toBe(2);
        ExecutionFixtures::setMode('documents:stage:screening', ControlMode::Paused);
        $before = $stages->orderBy('scope_key')->get();
        app(SmartTargetResolver::class)->confirmLaunch('restored', 'fixture-model');
        expect($stages->get())->toEqual($before)
            ->and(DB::table('prc_process_incidents')->where('kind', 'llm_all_routes_exhausted')->where('state', 'resolved')->count())->toBe(1);
        Http::assertNothingSent();
    } finally {
        $this->travelBack();
        foreach ($channels as $channel) {
            Log::forgetChannel($channel);
        }
        File::deleteDirectory($directory);
    }
});
