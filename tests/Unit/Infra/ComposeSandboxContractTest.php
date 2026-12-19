<?php

declare(strict_types=1);

use App\Services\Procurement\Prepare\Tools\BoundedToolProcess;
use App\Support\Time\Monotonic;
use Illuminate\Support\Facades\Context;
use Laravel\Horizon\ProvisioningPlan;
use Symfony\Component\Yaml\Yaml;

test('образ планировщика содержит инструменты для проверки вложений до очистки', function (): void {
    $dockerfile = file_get_contents(base_path('docker/php/Dockerfile'));
    $base = explode('FROM app-base AS development', $dockerfile, 2)[0];
    expect($base)->toMatch('/apt-get install [^&]*\bpython3\b/')
        ->toMatch('/apt-get install [^&]*\b7zip\b/')
        ->toMatch('/apt-get install [^&]*\bunar\b/');
});

test('docker-compose.yml и docker-compose.prod.yml разделяют horizon и Zero-Secrets horizon-prepare с depends_on redis-cache и minio', function (): void {
    $dev = Yaml::parseFile(base_path('docker-compose.yml'));
    $prod = Yaml::parseFile(base_path('docker-compose.prod.yml'));

    expect($dev)->toBeArray()->and($prod)->toBeArray();

    // Dev horizon vs horizon-prepare
    expect($dev['services']['horizon']['build']['target'] ?? null)->toBe('development-analysis')
        ->and($dev['services']['horizon']['environment']['HORIZON_ENV'] ?? null)->toBe('local-core')
        ->and($dev['services']['horizon']['environment']['HORIZON_ROLE'] ?? null)->toBe('core')
        ->and($dev['services']['horizon']['command'] ?? null)->toBe(['php', 'artisan', 'horizon', '--environment=local-core'])
        ->and($dev['services']['horizon']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio'])
        ->and($dev['services']['scheduler']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio'])
        ->and($dev['services']['process-relay']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio'])
        ->and($dev['services']['app']['environment']['REDIS_CACHE_HOST'] ?? null)->toBe('redis-cache')
        ->and($dev['services']['app']['depends_on'])->toHaveKeys(['postgres', 'redis', 'redis-cache', 'minio'])
        ->and($dev['services']['redis-cache']['healthcheck'] ?? null)->toBeArray();

    // Prod horizon vs horizon-prepare
    expect($prod['services']['horizon']['image'] ?? null)->toContain('agelto/app')
        ->and($prod['services']['horizon']['pids_limit'] ?? null)->toBe(1024)
        ->and($prod['services']['horizon']['environment']['HORIZON_ENV'] ?? null)->toBe('production-core')
        ->and($prod['services']['horizon']['environment']['HORIZON_ROLE'] ?? null)->toBe('core')
        ->and($prod['services']['horizon']['command'] ?? null)->toBe(['php', 'artisan', 'horizon', '--environment=production-core'])
        ->and($prod['services']['horizon']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio'])
        ->and($prod['services']['scheduler']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio'])
        ->and($prod['services']['process-relay']['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio']);

    // Private per-role APP_CONFIG_CACHE and bootstrap/cache isolation
    expect($dev['services']['app']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/app-config.php')
        ->and($dev['services']['horizon']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/horizon-config.php')
        ->and($dev['services']['horizon-prepare']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/horizon-prepare-config.php')
        ->and($prod['services']['app']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/app-config.php')
        ->and($prod['services']['horizon']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/horizon-config.php')
        ->and($prod['services']['horizon-prepare']['environment']['APP_CONFIG_CACHE'] ?? null)->toBe('/var/www/html/bootstrap/cache/horizon-prepare-config.php')
        ->and($dev['services']['horizon']['volumes'] ?? [])->not->toContain('app_bootstrap_cache:/var/www/html/bootstrap/cache')
        ->and($dev['services']['horizon-prepare']['volumes'] ?? [])->not->toContain('./:/var/www/html')
        ->and($dev['services']['horizon-prepare']['volumes'] ?? [])->not->toContain('app_bootstrap_cache:/var/www/html/bootstrap/cache')
        ->and($dev['services']['horizon-prepare']['volumes'] ?? [])->toContain(
            './app:/var/www/html/app:ro',
            './config:/var/www/html/config:ro',
            './vendor:/var/www/html/vendor:ro',
            './artisan:/var/www/html/artisan:ro',
            './composer.json:/var/www/html/composer.json:ro',
            'horizon_prepare_storage:/var/www/html/storage',
            'pipeline_tmp:/var/www/html/storage/app/private/pipeline-tmp',
            'prepare_workspaces:/var/www/html/storage/app/private/documents/uploads',
        )
        ->and($prod['services']['horizon-prepare']['volumes'] ?? [])->toBe([
            'horizon_prepare_storage:/var/www/html/storage',
            'pipeline_tmp:/var/www/html/storage/app/private/pipeline-tmp',
            'prepare_workspaces:/var/www/html/storage/app/private/documents/uploads',
        ]);

    foreach (['dev' => $dev, 'prod' => $prod] as $mode => $compose) {
        expect($compose['services']['horizon-prepare']['volumes'] ?? [])->not->toContain('app_storage:/var/www/html/storage');
        expect($compose['services']['process-reconciler']['volumes'] ?? [])->toContain(
            'pipeline_tmp:/var/www/html/storage/app/private/pipeline-tmp',
            'prepare_workspaces:/var/www/html/storage/app/private/documents/uploads',
        );
        expect($compose['services']['scheduler']['volumes'] ?? [])->toContain(
            'pipeline_tmp:/var/www/html/storage/app/private/pipeline-tmp',
        );
        expect($compose['volumes'] ?? [])->toHaveKeys(['horizon_prepare_storage', 'pipeline_tmp', 'prepare_workspaces']);
    }

    // Role-specific Horizon healthchecks
    expect($dev['services']['horizon']['healthcheck']['test'][1] ?? '')->toContain('horizon:role-status --role=core')
        ->and($dev['services']['horizon-prepare']['healthcheck']['test'][1] ?? '')->toContain('horizon:role-status --role=prepare')
        ->and($prod['services']['horizon']['healthcheck']['test'][1] ?? '')->toContain('horizon:role-status --role=core')
        ->and($prod['services']['horizon-prepare']['healthcheck']['test'][1] ?? '')->toContain('horizon:role-status --role=prepare');

    $zeroSecretsEnvKeys = [
        'GEMINI_API_KEY',
        'OPENAI_API_KEY',
        'OPENAI_ADMIN_KEY',
        'OPENAI_COMPATIBLE_API_KEY',
        'TELEGRAM_BOT_TOKEN',
        'TELEGRAM_CHAT_ID',
        'AGENTHUB_CLIENT_TOKEN',
        'AGENTHUB_WEBHOOK_SECRET',
        'PROXYMA_WIRE_DIGEST_KEY',
        'PROXYMA_WIRE_DIGEST_KEY_FILE',
    ];

    foreach (['dev' => $dev, 'prod' => $prod] as $mode => $compose) {
        $prepare = $compose['services']['horizon-prepare'] ?? null;
        expect($prepare)->toBeArray("horizon-prepare missing in {$mode}")
            ->and($prepare['read_only'] ?? null)->toBeTrue()
            ->and($prepare['user'] ?? null)->toBe('33:33')
            ->and($prepare['cap_drop'] ?? null)->toBe(['ALL'])
            ->and($prepare['security_opt'] ?? [])->toContain('no-new-privileges:true')
            ->and($prepare['mem_limit'] ?? null)->toBe('4g')
            ->and($prepare['pids_limit'] ?? null)->toBe(1024)
            ->and($prepare['networks'] ?? [])->toBe(['document-sandbox'])
            ->and($prepare['command'] ?? null)->toBe(['php', 'artisan', 'horizon', '--environment=prepare'])
            ->and($prepare['environment']['HORIZON_ENV'] ?? null)->toBe('prepare')
            ->and($prepare['environment']['HORIZON_ROLE'] ?? null)->toBe('prepare')
            ->and($prepare['environment']['AGENTHUB_ENABLED'] ?? null)->toBe('false')
            ->and($prepare['depends_on'])->toHaveKeys(['app', 'postgres', 'redis', 'redis-cache', 'minio']);

        $secretSources = array_map(
            static fn (mixed $item): mixed => is_array($item) ? ($item['source'] ?? null) : $item,
            $prepare['secrets'] ?? [],
        );
        expect($secretSources)->toBe([
            'prepare_app_key',
            'prepare_db_password',
            'prepare_redis_password',
            'prepare_minio_app_password',
        ]);

        foreach ($zeroSecretsEnvKeys as $key) {
            expect($prepare['environment'][$key] ?? null)->toBe('');
        }

        expect($compose['networks']['document-sandbox']['internal'] ?? null)->toBeTrue();
        expect($compose['services']['postgres']['networks'] ?? [])->toContain('document-sandbox');
        expect($compose['services']['redis']['networks'] ?? [])->toContain('document-sandbox');
        expect($compose['services']['redis-cache']['networks'] ?? [])->toContain('document-sandbox');
        expect($compose['services']['minio']['networks'] ?? [])->toContain('document-sandbox');
    }

    expect($dev['services']['horizon-prepare']['build']['target'] ?? null)->toBe('development-prepare')
        ->and($prod['services']['horizon-prepare']['image'] ?? null)->toContain('agelto/worker-prepare');
});

test('BoundedToolProcess strips all secret environment variables before spawning subprocesses', function (): void {
    $tools = new BoundedToolProcess;
    $secrets = [
        'GEMINI_API_KEY' => 'secret-gemini',
        'OPENAI_API_KEY' => 'secret-openai',
        'TELEGRAM_BOT_TOKEN' => 'secret-tg',
        'AGENTHUB_CLIENT_TOKEN' => 'secret-hub',
        'PROXYMA_WIRE_DIGEST_KEY' => 'secret-proxyma',
    ];
    // The runtime may already export these; later tests and their child processes still need the originals.
    $original = array_map(static fn (string $name): string|false => getenv($name), array_combine(array_keys($secrets), array_keys($secrets)));
    foreach ($secrets as $name => $value) {
        putenv("{$name}={$value}");
    }

    try {
        $sanitized = $tools->sanitizeEnvironment('/tmp/test-sandbox');
        expect($sanitized['GEMINI_API_KEY'] ?? null)->toBeFalse()
            ->and($sanitized['OPENAI_API_KEY'] ?? null)->toBeFalse()
            ->and($sanitized['TELEGRAM_BOT_TOKEN'] ?? null)->toBeFalse()
            ->and($sanitized['AGENTHUB_CLIENT_TOKEN'] ?? null)->toBeFalse()
            ->and($sanitized['PROXYMA_WIRE_DIGEST_KEY'] ?? null)->toBeFalse()
            ->and($sanitized['APP_KEY'] ?? null)->toBeFalse()
            ->and($sanitized['DB_PASSWORD'] ?? null)->toBeFalse()
            ->and($sanitized['TMPDIR'] ?? null)->toBe('/tmp/test-sandbox')
            ->and($sanitized['HOME'] ?? null)->toBe('/tmp/test-sandbox');

        $output = $tools->inWorkspace('env_strip_', static fn (string $dir): string => $tools->run(
            command: [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10,
        ));
        $childEnv = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        expect($childEnv)->toBeArray()
            ->and($childEnv)->not->toHaveKeys([
                'GEMINI_API_KEY',
                'OPENAI_API_KEY',
                'TELEGRAM_BOT_TOKEN',
                'AGENTHUB_CLIENT_TOKEN',
                'PROXYMA_WIRE_DIGEST_KEY',
                'APP_KEY',
                'DB_PASSWORD',
                'REDIS_PASSWORD',
            ])
            ->and($childEnv['HOME'] ?? null)->toBeString()
            ->and($childEnv['TMPDIR'] ?? null)->toBeString();
    } finally {
        foreach ($original as $name => $value) {
            putenv($value === false ? $name : "{$name}={$value}");
        }
    }
});

test('docker/compose.supervisor.yml настроен как read-only sidecar без секретов с общим сокетом для process-*', function (): void {
    $supervisorCompose = Yaml::parseFile(base_path('docker/compose.supervisor.yml'));
    $sidecar = $supervisorCompose['services']['agelto-supervisor'] ?? null;

    expect($sidecar)->toBeArray()
        ->and($sidecar['image'] ?? null)->toContain('agelto/supervisor')
        ->and($sidecar['build']['context'] ?? null)->toBe('.')
        ->and($sidecar['build']['dockerfile'] ?? null)->toBe('docker/supervisor/Dockerfile')
        ->and($sidecar['user'] ?? null)->toBe('33:33')
        ->and($sidecar['read_only'] ?? null)->toBeTrue()
        ->and($sidecar['cap_drop'] ?? null)->toBe(['ALL'])
        ->and($sidecar['security_opt'] ?? [])->toContain('no-new-privileges:true')
        ->and($sidecar['depends_on']['app']['condition'] ?? null)->toBe('service_healthy')
        ->and($sidecar)->not->toHaveKey('secrets')
        ->and($sidecar['volumes'] ?? [])->toContain(
            './docker/supervisor/supervisor.sidecar.toml:/etc/agelto/supervisor.toml:ro',
            'supervisor_sock:/var/run/agelto-supervisor',
            'app_storage:/var/www/html/storage:ro',
        );

    foreach (['process-relay' => 'relay', 'process-reconciler' => 'reconcile', 'process-feeder' => 'feed', 'process-projector' => 'project'] as $service => $role) {
        $cfg = $supervisorCompose['services'][$service] ?? null;
        expect($cfg)->toBeArray()
            ->and($cfg['environment']['AGELTO_SUPERVISOR_SOCK'] ?? null)->toBe('/var/run/agelto-supervisor/supervisor.sock')
            ->and($cfg['environment']['AGELTO_SUPERVISOR_ROLE'] ?? null)->toBe($role)
            ->and($cfg['volumes'] ?? [])->toContain('supervisor_sock:/var/run/agelto-supervisor');
    }

    $sidecarToml = file_get_contents(base_path('docker/supervisor/supervisor.sidecar.toml'));
    expect($sidecarToml)->toBeString()
        ->toContain('socket_path = "/var/run/agelto-supervisor/supervisor.sock"')
        ->toContain('path = "/var/www/html/storage"')
        ->toContain('[[heartbeats]]')
        ->toContain('name = "feed"', 'service_name = "process-feeder"')
        ->toContain('name = "relay"', 'service_name = "process-relay"')
        ->toContain('name = "project"', 'service_name = "process-projector"')
        ->toContain('name = "reconcile"', 'service_name = "process-reconciler"')
        ->toContain('expiry_secs = ')
        ->not->toContain('/var/www/html/artisan');

    $dockerfile = file_get_contents(base_path('docker/php/Dockerfile'));
    expect($dockerfile)->toBeString()
        ->toContain('qpdf');
});

test('Horizon ProvisioningPlan разделяет core и prepare окружения, а BoundedToolProcess ограничивает память до 2 GiB', function (): void {
    $plan = ProvisioningPlan::get('test-master');

    $coreSupervisors = collect($plan->parsed['production-core'] ?? [])
        ->filter(fn ($opt): bool => $opt->maxProcesses > 0)
        ->keys()
        ->all();
    $prepareSupervisors = collect($plan->parsed['prepare'] ?? [])
        ->filter(fn ($opt): bool => $opt->maxProcesses > 0)
        ->keys()
        ->all();

    expect($coreSupervisors)->not->toContain('supervisor-process-prepare')
        ->toContain('supervisor-1', 'supervisor-process-listing', 'supervisor-process-acquisition', 'supervisor-process-download', 'supervisor-process-ai', 'supervisor-process-publication')
        ->and($prepareSupervisors)->toBe(['supervisor-process-prepare'])
        ->and(BoundedToolProcess::DEFAULT_MEMORY_BYTES)->toBe(2_147_483_648);
});

test('BoundedToolProcess + tool_supervisor.py пробрасывают AGELTO_TRACE_ID только при валидном trace_id и очищают невалидные значения', function (): void {
    $tools = new BoundedToolProcess;
    $hadContext = Context::has('trace_id');
    $prevContext = $hadContext ? Context::get('trace_id') : null;
    $prevEnv = getenv('AGELTO_TRACE_ID');

    try {
        Context::forget('trace_id');
        Context::add('trace_id', '01234567-89AB-CDEF-0123-456789ABCDEF');

        $validOut = $tools->inWorkspace('trace_valid_', static fn (string $dir): string => $tools->run(
            command: [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10,
        ));
        $validEnv = json_decode($validOut, true, flags: JSON_THROW_ON_ERROR);
        expect($validEnv['AGELTO_TRACE_ID'] ?? null)->toBe('0123456789abcdef0123456789abcdef');

        // Even if parent OS env has AGELTO_TRACE_ID, missing/invalid Context must drop it.
        putenv('AGELTO_TRACE_ID=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        Context::forget('trace_id');
        $absentOut = $tools->inWorkspace('trace_absent_', static fn (string $dir): string => $tools->run(
            command: [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10,
        ));
        $absentEnv = json_decode($absentOut, true, flags: JSON_THROW_ON_ERROR);
        expect($absentEnv)->not->toHaveKey('AGELTO_TRACE_ID');

        Context::add('trace_id', 'not-a-valid-trace');
        $invalidOut = $tools->inWorkspace('trace_invalid_', static fn (string $dir): string => $tools->run(
            command: [PHP_BINARY, '-r', 'echo json_encode(getenv());'],
            directory: $dir,
            execution: null,
            deadline: Monotonic::seconds() + 10,
        ));
        $invalidEnv = json_decode($invalidOut, true, flags: JSON_THROW_ON_ERROR);
        expect($invalidEnv)->not->toHaveKey('AGELTO_TRACE_ID');
    } finally {
        Context::forget('trace_id');
        if ($hadContext) {
            Context::add('trace_id', $prevContext);
        }
        putenv($prevEnv === false ? 'AGELTO_TRACE_ID' : "AGELTO_TRACE_ID={$prevEnv}");
    }
});
