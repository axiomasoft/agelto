<?php

declare(strict_types=1);

use App\Dto\Procurement\Document\Storage\StorageDomainRef;
use App\Dto\Procurement\Network\Control\ProviderKey;
use App\Dto\Procurement\Platform\Identity\PlatformCode;
use App\Dto\Procurement\Process\Execution\QueueName;
use App\Dto\Procurement\Process\Primitives\ProcessUuid;
use App\Enums\Cleanup\CleanupHandlerKey;
use App\Enums\Llm\BuiltinProvider;
use App\Enums\Llm\ExecutionVia;
use App\Enums\Llm\TransportKind;
use App\Enums\Procurement\Document\DownloadTransportMode;
use App\Enums\Procurement\Document\StorageDomainKey;
use App\Enums\Procurement\Platform\SourceTransport;
use App\Repositories\Procurement\Ai\Execution\ExtractionQueueGroup;
use App\Services\Cleanup\CleanupRegistry;
use App\Services\Platforms\Eis\EisDefinition;
use App\Services\Procurement\Extraction\Prompts\SubtypePromptPack;

test('реестр сохраняет порядок встроенных политик и принимает ключи расширений', function (): void {
    $expected = [
        'process.outbox', 'analysis.states', 'analysis.drift', 'documents.blobs', 'documents.representations',
        'documents.non_estimates', 'documents.temporary', 'process.transitions', 'process.raw', 'process.staged',
        'analysis.diagnostics', 'proxyma.retention', 'llm.caches',
        'operational.admission_groups', 'operational.storage_reservations', 'operational.bh_tasks', 'operational.detail_snapshots',
        'operational.process_work', 'operational.operation_intents',
    ];
    $registry = app(CleanupRegistry::class);
    expect(array_column(CleanupHandlerKey::cases(), 'value'))->toBe($expected)
        ->and($registry->keys())->toBe($expected)
        ->and($registry->all()['analysis.drift']['defaults']['enabled'])->toBeFalse();

    $handlers = config('cleanup.handlers');
    $handlers['custom.gc'] = $handlers['documents.blobs'];
    config(['cleanup.handlers' => $handlers]);
    expect($registry->keys([CleanupHandlerKey::DocumentsBlobs, 'custom.gc', 'documents.blobs']))
        ->toBe(['documents.blobs', 'custom.gc'])
        ->and(fn () => $registry->keys(['CUSTOM.GC']))->toThrow(InvalidArgumentException::class);
});

test('домены настроек и импорта сохраняют разные правила вычисления UUID', function (): void {
    expect(array_keys(config('documents.storage')))->toBe(['documents.originals', 'documents.temporary']);
    foreach (['download', 'prepare'] as $stage) {
        expect(config("documents.$stage.durable_domain"))->toBe('documents.originals')
            ->and(config("documents.$stage.temporary_domain"))->toBe('documents.temporary');
    }
    $import = StorageDomainRef::forImport('s3.archive-1');
    expect(StorageDomainRef::configured(StorageDomainKey::Originals)->id)->toEqual(ProcessUuid::derived('storage-domain:documents.originals'))
        ->and($import->key)->toBe('documents.import:s3.archive-1')
        ->and($import->id)->toEqual(ProcessUuid::derived('documents.import:s3.archive-1'))
        ->and(StorageDomainRef::configured($import->key)->id)->toEqual(ProcessUuid::derived('storage-domain:documents.import:s3.archive-1'))
        ->and(fn () => StorageDomainRef::configured("invalid\n"))->toThrow(InvalidArgumentException::class);
});

test('встроенные коды согласованы с каталогом и не закрывают регистрацию новых источников', function (): void {
    expect(config('platforms.definitions.eis'))->toBe(EisDefinition::class)
        ->and(app(EisDefinition::class)->definition()->code->value)->toBe('eis')
        ->and((new PlatformCode('another_platform'))->value)->toBe('another_platform')
        ->and((new ProviderKey('custom.api'))->value)->toBe('custom.api')
        ->and(ProviderKey::AGENTHUB)->toBe(BuiltinProvider::AgentHub->value)
        ->and(array_column(BuiltinProvider::cases(), 'value'))->toBe(['agenthub', 'openai', 'gemini'])
        ->and(array_column(TransportKind::cases(), 'value'))->toBe(['agenthub_gateway', 'direct_api'])
        ->and(array_column(ExecutionVia::cases(), 'value'))->toBe(['agenthub_cli', 'agenthub_api', 'direct_api'])
        ->and(array_column(SourceTransport::cases(), 'value'))->toBe(['http', 'desktop_browser'])
        ->and(array_column(DownloadTransportMode::cases(), 'value'))->toBe(['http_then_browser_fallback', 'http_only', 'browser_only']);
});

test('Horizon и издатель сохраняют маршруты, порядок очередей и режим балансировки', function (bool $enabled): void {
    $flag = 'PROCESS_AI_SUBTYPE_QUEUES';
    $previous = $_SERVER[$flag] ?? null;
    $_SERVER[$flag] = $enabled ? 'true' : 'false';
    try {
        $process = require config_path('process.php');
        $horizon = require config_path('horizon.php');
    } finally {
        if ($previous === null) {
            unset($_SERVER[$flag]);
        } else {
            $_SERVER[$flag] = $previous;
        }
    }

    $groups = ['process-ai-extraction', 'process-ai-lsr_rim', 'process-ai-lsr_bim', 'process-ai-ks2_ks3',
        'process-ai-vor_p11', 'process-ai-os_ssrss', 'process-ai-kac_comm', 'process-ai-tech-spec'];
    $ai = $horizon['defaults']['supervisor-process-ai'];
    expect(ExtractionQueueGroup::queues())->toBe($groups)
        ->and($process['queue_groups'])->toBe($enabled ? ['extraction' => ExtractionQueueGroup::class] : [])
        ->and($ai['queue'])->toBe($enabled ? [...$groups, 'process-ai'] : ['process-ai'])
        ->and($ai['balance'])->toBe($enabled ? 'off' : 'auto')
        ->and(SubtypePromptPack::resolvePackKey(null))->toBe('lsr_rim')
        ->and(fn () => QueueName::registered('process-ai-unregistered', $groups))->toThrow(LogicException::class);

    foreach ($groups as $queue) {
        expect($horizon['waits']['process_ai:'.$queue] ?? null)->toBe($enabled ? 120 : null);
    }
    foreach ([
        'listing' => ['process_long', 'process-listing', 260],
        'detail' => ['process_short', 'process-acquisition', 110],
        'status_refresh' => ['process_short', 'process-acquisition', 110],
        'download' => ['process_download', 'process-download', 360],
        'prepare' => ['process_long', 'process-prepare', 260],
        'screening' => ['process_ai', 'process-ai', 400],
        'extraction' => ['process_ai', 'process-ai', 400],
        'publication' => ['process_short', 'process-publication', 110],
    ] as $stage => [$connection, $queue, $timeout]) {
        $consumer = $horizon['defaults']['supervisor-'.$queue];
        expect($process['queues'][$stage])->toBe(['connection' => $connection, 'queue' => $queue, 'job_timeout' => $timeout])
            ->and($consumer['connection'])->toBe($connection)
            ->and($consumer['queue'])->toContain($queue)
            ->and($horizon['waits'][$connection.':'.$queue])->toBe($connection === 'process_short' ? 60 : 120);
    }
})->with([false, true]);
