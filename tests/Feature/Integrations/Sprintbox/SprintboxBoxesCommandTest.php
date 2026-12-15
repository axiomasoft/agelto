<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

const SPRINTBOX_API = 'https://api.from.sh/sprintbox';

/** @return array<string, mixed> */
function sprintboxBoxPayload(): array
{
    return [
        'name' => 'box-1', 'description' => 'primary', 'distributive' => 'ubuntu2404', 'arch' => 'x64',
        'cpu_count' => 2, 'memory' => 2048, 'hdd_quota' => 10240, 'hdd_used' => 100, 'state_id' => 1,
        'state_description' => 'running', 'ipv4' => ['10.0.0.1'], 'ipv6' => [], 'use_vlan' => false,
        'services' => [['name' => 'box_jun_202602', 'count' => 1]], 'backups' => [], 'snapshots' => [],
    ];
}

/** @param array<string, mixed> $data */
function sprintboxOk(array $data): mixed
{
    return Http::response(['data' => $data, 'error' => null]);
}

beforeEach(function (): void {
    config(['services.sprintbox' => [
        'base_url' => SPRINTBOX_API, 'login' => 'cmd-login', 'api_key' => 'cmd-secret-key',
        'timeout' => 5, 'retry_times' => 1, 'retry_sleep_ms' => 0,
    ]]);
});

test('list печатает таблицу боксов, а с --json отдаёт исходные данные API', function (): void {
    Http::fake([SPRINTBOX_API.'/boxes/list' => sprintboxOk(['box-1' => sprintboxBoxPayload()])]);

    expect(Artisan::call('sprintbox:boxes'))->toBe(0);
    expect(Artisan::output())->toContain('box-1', '10.0.0.1', 'running', '2c / 2048MB', 'box_jun_202602');

    expect(Artisan::call('sprintbox:boxes', ['action' => 'list', '--json' => true]))->toBe(0);
    $decoded = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($decoded[0]['name'])->toBe('box-1');
});

test('show требует имя бокса и печатает данные одного бокса', function (): void {
    Http::fake([SPRINTBOX_API.'/box/show' => sprintboxOk(sprintboxBoxPayload())]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'show']))->toBe(1);
    expect(Artisan::output())->toContain('Box name is required for show.');
    Http::assertNothingSent();

    expect(Artisan::call('sprintbox:boxes', ['action' => 'show', 'target' => ' box-1 ']))->toBe(0);
    expect(Artisan::output())->toContain('"name": "box-1"');
    Http::assertSent(fn (Request $request): bool => $request['box_name'] === 'box-1');
});

test('add передаёт опции создания и ждёт задачу при --wait', function (): void {
    Http::fake([
        SPRINTBOX_API.'/box/add' => sprintboxOk(['id' => 'task-1']),
        SPRINTBOX_API.'/status/show' => sprintboxOk(['id' => 'task-1', 'status' => 'finished']),
    ]);

    $code = Artisan::call('sprintbox:boxes', [
        'action' => 'add', '--service' => 'svc', '--distributive' => 'debian', '--arch' => 'x86',
        '--desc' => 'new box', '--pubkey' => 'ssh-ed25519 AAA', '--wait' => true,
    ]);

    expect($code)->toBe(0)->and(Artisan::output())->toContain('Task created: task-1', 'Task task-1: finished');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/box/add')
        && $request['service'] === 'svc' && $request['distributive'] === 'debian' && $request['arch'] === 'x86'
        && $request['box_desc'] === 'new box' && $request['pubkey'] === 'ssh-ed25519 AAA');
});

test('add без --wait только создаёт задачу, а незавершённая при --wait задача даёт ошибку', function (): void {
    Http::fake([
        SPRINTBOX_API.'/box/add' => sprintboxOk(['id' => 'task-2']),
        SPRINTBOX_API.'/status/show' => sprintboxOk(['id' => 'task-2', 'status' => 'error']),
    ]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'add']))->toBe(0);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/box/add')
        && ! isset($request['box_desc']) && ! isset($request['pubkey']));
    Http::assertNotSent(fn (Request $request): bool => str_ends_with($request->url(), '/status/show'));

    expect(Artisan::call('sprintbox:boxes', ['action' => 'add', '--wait' => true]))->toBe(1);
    expect(Artisan::output())->toContain('Task task-2: error');
});

test('delete, start, stop и restart вызывают свой endpoint и требуют имя бокса', function (string $action): void {
    Http::fake([
        SPRINTBOX_API.'/box/'.$action => sprintboxOk(['id' => 'task-'.$action]),
        SPRINTBOX_API.'/status/show' => sprintboxOk(['id' => 'task-'.$action, 'status' => 'started']),
    ]);

    expect(Artisan::call('sprintbox:boxes', ['action' => $action]))->toBe(1);
    expect(Artisan::output())->toContain("Box name is required for {$action}.");

    $args = ['action' => $action, 'target' => 'box-1'];
    if ($action === 'delete') {
        $args['--force'] = true;
    }

    expect(Artisan::call('sprintbox:boxes', $args))->toBe(0);
    expect(Artisan::output())->toContain("Task created ({$action} box-1): task-{$action}");
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/box/'.$action) && $request['box_name'] === 'box-1');
})->with(['delete', 'start', 'stop', 'restart']);

test('delete без --force отклоняется в неинтерактивном режиме и спрашивает подтверждение в интерактивном', function (): void {
    Http::fake([
        SPRINTBOX_API.'/box/delete' => sprintboxOk(['id' => 'task-delete']),
    ]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'delete', 'target' => 'box-1', '--no-interaction' => true]))->toBe(1);
    expect(Artisan::output())->toContain('Refusing to delete box without --force in non-interactive mode.');
    Http::assertNothingSent();

    $this->artisan('sprintbox:boxes', ['action' => 'delete', 'target' => 'box-1'])
        ->expectsConfirmation("Delete Sprintbox VDS 'box-1'? This action is irreversible.", 'no')
        ->expectsOutputToContain('Delete aborted.')
        ->assertExitCode(1);
    Http::assertNothingSent();

    $this->artisan('sprintbox:boxes', ['action' => 'delete', 'target' => 'box-1'])
        ->expectsConfirmation("Delete Sprintbox VDS 'box-1'? This action is irreversible.", 'yes')
        ->expectsOutputToContain('Task created (delete box-1): task-delete')
        ->assertExitCode(0);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/box/delete') && $request['box_name'] === 'box-1');
});

test('асинхронное действие с --wait возвращает успех только для завершённой задачи', function (): void {
    Http::fake([
        SPRINTBOX_API.'/box/stop' => sprintboxOk(['id' => 'task-9']),
        SPRINTBOX_API.'/status/show' => sprintboxOk(['id' => 'task-9', 'status' => 'finished']),
    ]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'stop', 'target' => 'box-1', '--wait' => true]))->toBe(0);
    expect(Artisan::output())->toContain('Task task-9: finished');
});

test('services и distributives печатают каталог', function (): void {
    Http::fake([
        SPRINTBOX_API.'/services/list' => sprintboxOk(['s' => ['name' => 'box_jun_202602', 'description' => 'Junior', 'fee' => 220]]),
        SPRINTBOX_API.'/distributives/list' => sprintboxOk(['d' => ['name' => 'ubuntu2404', 'description' => 'Ubuntu', 'x64' => true, 'x86' => false]]),
    ]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'services']))->toBe(0);
    expect(Artisan::output())->toContain('box_jun_202602', 'Junior', '220');

    expect(Artisan::call('sprintbox:boxes', ['action' => 'distributives']))->toBe(0);
    expect(Artisan::output())->toContain('ubuntu2404', 'yes', 'no');
});

test('task требует ID, печатает статус и падает для задачи в ошибке', function (): void {
    Http::fake([SPRINTBOX_API.'/status/show' => Http::sequence()
        ->push(['data' => ['id' => 't-1', 'status' => 'started'], 'error' => null])
        ->push(['data' => ['id' => 't-1', 'status' => 'error'], 'error' => null])]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'task']))->toBe(1);
    expect(Artisan::output())->toContain('Task ID is required.');

    expect(Artisan::call('sprintbox:boxes', ['action' => 'task', 'target' => 't-1']))->toBe(0);
    expect(Artisan::output())->toContain('Task t-1: started');

    expect(Artisan::call('sprintbox:boxes', ['action' => 'task', 'target' => 't-1']))->toBe(1);
});

test('неизвестное действие и ошибка API завершаются кодом 1 без раскрытия ключа', function (): void {
    Http::fake([SPRINTBOX_API.'/boxes/list' => Http::response(
        ['data' => null, 'error' => ['code' => 'E_AUTH', 'description' => 'bad key cmd-secret-key']], 403,
    )]);

    expect(Artisan::call('sprintbox:boxes', ['action' => 'explode']))->toBe(1);
    expect(Artisan::output())->toContain('Unknown action: explode');

    expect(Artisan::call('sprintbox:boxes', ['action' => 'list']))->toBe(1);
    expect(Artisan::output())->toContain('E_AUTH', '***')->not->toContain('cmd-secret-key');
});

test('sprintbox:boxes show и list --json не печатают пароли VNC и другие секреты', function (): void {
    $box = ['name' => 'box-1', 'description' => 'spb', 'vnc_password' => 'vnc-secret-123', 'access' => ['root_password' => 'root-secret-456']];
    Http::fake([
        SPRINTBOX_API.'/box/show' => sprintboxOk($box),
        SPRINTBOX_API.'/boxes/list' => sprintboxOk(['box-1' => $box]),
    ]);

    foreach ([['action' => 'show', 'target' => 'box-1'], ['action' => 'list', '--json' => true]] as $arguments) {
        expect(Artisan::call('sprintbox:boxes', $arguments))->toBe(0);
        expect(Artisan::output())->toContain('"name": "box-1"', '"vnc_password": "***"')
            ->not->toContain('vnc-secret-123')
            ->not->toContain('root-secret-456');
    }
});
