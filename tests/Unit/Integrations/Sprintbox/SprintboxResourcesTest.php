<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations\Sprintbox;

use App\Integrations\Sprintbox\Dto\BackupDto;
use App\Integrations\Sprintbox\Dto\DtoCast;
use App\Integrations\Sprintbox\Dto\ScheduledBackupDto;
use App\Integrations\Sprintbox\Exceptions\SprintboxApiException;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;
use App\Integrations\Sprintbox\SprintboxClient;
use App\Integrations\Sprintbox\SprintboxConfig;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

function sprintboxResourceClient(): SprintboxClient
{
    return new SprintboxClient(new SprintboxConfig('https://api.from.sh/sprintbox', 'res-login', 'res-key-0001', 5, 1, 0));
}

/** @return list<array{string, array<string, mixed>}> */
function sprintboxRequests(): array
{
    return array_map(
        static fn (array $pair): array => [substr($pair[0]->url(), strlen('https://api.from.sh/sprintbox/')), $pair[0]->data()],
        Http::recorded()->all(),
    );
}

test('ресурс боксов отправляет каждое действие на свой endpoint с нужными полями', function (): void {
    Http::fake(['https://api.from.sh/sprintbox/*' => Http::response(['data' => ['id' => 'task-1'], 'error' => null])]);
    $boxes = sprintboxResourceClient()->boxes();

    foreach ([
        $boxes->modify('box-1', service: 'svc', rootPassword: true),
        $boxes->modify('box-2'),
        $boxes->reinstall('box-1', ['distributive' => 'debian', 'arch' => 'x64']),
        $boxes->restore('box-1', 'backup-1'),
        $boxes->addToLocalNetwork('box-1'),
        $boxes->removeFromLocalNetwork('box-1'),
        $boxes->start('box-1'),
        $boxes->stop('box-1'),
        $boxes->restart('box-1'),
    ] as $task) {
        expect($task->id)->toBe('task-1');
    }

    expect(sprintboxRequests())->toBe([
        ['box/modify', ['box_name' => 'box-1', 'service' => 'svc', 'root_password' => true]],
        ['box/modify', ['box_name' => 'box-2']],
        ['box/reinstall', ['box_name' => 'box-1', 'distributive' => 'debian', 'arch' => 'x64']],
        ['box/restore', ['box_name' => 'box-1', 'backup_name' => 'backup-1']],
        ['box/local-add', ['box_name' => 'box-1']],
        ['box/local-delete', ['box_name' => 'box-1']],
        ['box/start', ['box_name' => 'box-1']],
        ['box/stop', ['box_name' => 'box-1']],
        ['box/restart', ['box_name' => 'box-1']],
    ]);
});

test('ресурс бэкапов различает один бэкап и список и управляет расписанием', function (): void {
    Http::fake([
        'https://api.from.sh/sprintbox/backup/show' => Http::sequence()
            ->push(['data' => ['backup_name' => 'b-1', 'backup_desc' => 'single', 'size' => '512', 'date' => '2026-12-01', 'state' => 'ready'], 'error' => null])
            ->push(['data' => ['b-1' => ['name' => 'b-1'], 'b-2' => ['name' => 'b-2', 'created_at' => '2026-12-02'], 'skip' => 'scalar'], 'error' => null]),
        'https://api.from.sh/sprintbox/backup/scheduled-show' => Http::response(['data' => [
            'box-1' => ['enabled' => false, 'time_of_day_start' => '3', 'time_of_day_end' => 5],
            'box-2' => ['box_name' => 'box-2-real', 'scheduled' => true],
            'ignored' => 'scalar',
        ], 'error' => null]),
        'https://api.from.sh/sprintbox/*' => Http::response(['data' => ['id' => 'task-b'], 'error' => null]),
    ]);
    $backups = sprintboxResourceClient()->backups();

    $single = $backups->show('box-1');
    expect($single)->toHaveCount(1)
        ->and($single[0]->name)->toBe('b-1')->and($single[0]->description)->toBe('single')
        ->and($single[0]->sizeMb)->toBe(512)->and($single[0]->createdAt)->toBe('2026-12-01')->and($single[0]->state)->toBe('ready');

    $list = $backups->show('box-1');
    expect(array_map(static fn (BackupDto $b): string => $b->name, $list))->toBe(['b-1', 'b-2'])
        ->and($list[1]->createdAt)->toBe('2026-12-02')->and($list[1]->sizeMb)->toBeNull();

    $scheduled = $backups->scheduledShow(['box-1', 'box-2']);
    expect(array_map(static fn (ScheduledBackupDto $s): array => [$s->boxName, $s->enabled, $s->timeOfDayStart, $s->timeOfDayEnd], $scheduled))
        ->toBe([['box-1', false, 3, 5], ['box-2-real', true, null, null]]);

    expect($backups->add('box-1', 'nightly', live: true)->id)->toBe('task-b')
        ->and($backups->delete('b-1')->id)->toBe('task-b')
        ->and($backups->scheduledOn('box-1', 1, 2))->toBe(['id' => 'task-b'])
        ->and($backups->scheduledOn('box-1'))->toBe(['id' => 'task-b'])
        ->and($backups->scheduledModify('box-1', timeOfDayEnd: 7))->toBe(['id' => 'task-b'])
        ->and($backups->scheduledModify('box-1', timeOfDayStart: 4))->toBe(['id' => 'task-b'])
        ->and($backups->scheduledOff('box-1'))->toBe(['id' => 'task-b']);

    $sent = array_slice(sprintboxRequests(), 3);
    expect($sent)->toBe([
        ['backup/add', ['box_name' => 'box-1', 'backup_desc' => 'nightly', 'live' => true]],
        ['backup/delete', ['backup_name' => 'b-1']],
        ['backup/scheduled-on', ['box_name' => 'box-1', 'time_of_day_start' => 1, 'time_of_day_end' => 2]],
        ['backup/scheduled-on', ['box_name' => 'box-1']],
        ['backup/scheduled-modify', ['box_name' => 'box-1', 'time_of_day_end' => 7]],
        ['backup/scheduled-modify', ['box_name' => 'box-1', 'time_of_day_start' => 4]],
        ['backup/scheduled-off', ['box_name' => 'box-1']],
    ]);
});

test('клиент превращает любые формы ответа в типизированный результат или ошибку', function (): void {
    Http::fake([
        'https://api.from.sh/sprintbox/scalar' => Http::response(['data' => 'plain', 'error' => null]),
        'https://api.from.sh/sprintbox/empty' => Http::response(['error' => false]),
        'https://api.from.sh/sprintbox/not-json' => Http::response('<html>boom</html>', 200),
        'https://api.from.sh/sprintbox/string-error' => Http::response(['error' => 'quota exceeded res-key-0001'], 200),
        'https://api.from.sh/sprintbox/message-error' => Http::response(['error' => ['code' => 7, 'message' => 'denied']], 200),
        'https://api.from.sh/sprintbox/array-error' => Http::response(['error' => ['foo' => 'bar']], 200),
        'https://api.from.sh/sprintbox/raw-error' => Http::response('gateway down', 502),
        'https://api.from.sh/sprintbox/silent-error' => Http::response('', 404),
    ]);
    $client = sprintboxResourceClient();

    expect($client->post('/scalar'))->toBe(['value' => 'plain'])->and($client->post('empty'))->toBe([]);

    expect(fn () => $client->post('not-json'))->toThrow(SprintboxException::class, 'Invalid JSON response from Sprintbox on not-json (HTTP 200)');

    $caught = static function (string $endpoint) use ($client): SprintboxApiException {
        try {
            $client->post($endpoint);
        } catch (SprintboxApiException $e) {
            return $e;
        }

        throw new \LogicException('API error expected for '.$endpoint);
    };

    $string = $caught('string-error');
    expect($string->apiErrorCode)->toBeNull()->and($string->getMessage())->toContain('quota exceeded ***')->not->toContain('res-key-0001');
    $message = $caught('message-error');
    expect($message->apiErrorCode)->toBe('7')->and($message->apiErrorDescription)->toBe('denied')->and($message->httpStatus)->toBe(200);
    expect($caught('array-error')->apiErrorDescription)->toBe('{"foo":"bar"}');
    expect($caught('raw-error')->apiErrorDescription)->toBe('gateway down');
    expect($caught('silent-error')->apiErrorDescription)->toBe('HTTP 404');
});

test('сетевой сбой оборачивается в SprintboxException без секретов', function (): void {
    Http::fake(['https://api.from.sh/sprintbox/*' => static function (): never {
        throw new ConnectionException('cannot reach api.from.sh with res-key-0001');
    }]);

    try {
        sprintboxResourceClient()->boxes()->list();
        $this->fail('SprintboxException expected');
    } catch (SprintboxException $e) {
        expect($e->getMessage())->toContain('Sprintbox request failed on boxes/list')->not->toContain('res-key-0001');
        expect($e->getPrevious())->toBeInstanceOf(ConnectionException::class);
    }
});

test('waitForTask возвращает ошибочную задачу и падает по таймауту', function (): void {
    Http::fake(['https://api.from.sh/sprintbox/status/show' => Http::sequence()
        ->push(['data' => ['id' => 't', 'status' => 'started'], 'error' => null])
        ->push(['data' => ['id' => 't', 'status' => 'error'], 'error' => null])]);
    $client = sprintboxResourceClient();

    expect($client->waitForTask('t', timeoutSeconds: 5, pollIntervalSeconds: 0)->isFailed())->toBeTrue();

});

test('waitForTask падает по таймауту, если задача так и не завершилась', function (): void {
    Http::fake(['https://api.from.sh/sprintbox/status/show' => Http::response(['data' => ['id' => 't', 'status' => 'started'], 'error' => null])]);

    expect(fn () => sprintboxResourceClient()->waitForTask('t', timeoutSeconds: 0, pollIntervalSeconds: 0))
        ->toThrow(SprintboxException::class, 'Timed out waiting for Sprintbox task t (last status: started)');
});

test('waitForTask спит между опросами, пока задача не завершится', function (): void {
    Http::fake(['https://api.from.sh/sprintbox/status/show' => Http::sequence()
        ->push(['data' => ['id' => 't', 'status' => 'started'], 'error' => null])
        ->push(['data' => ['id' => 't', 'status' => 'finished'], 'error' => null])]);

    $started = microtime(true);
    $status = sprintboxResourceClient()->waitForTask('t', timeoutSeconds: 10, pollIntervalSeconds: 1);

    expect($status->isFinished())->toBeTrue()->and(microtime(true) - $started)->toBeGreaterThanOrEqual(0.9);
});

test('конфигурация читается из config/services, нормализуется и требует адрес и ключи', function (): void {
    config(['services.sprintbox' => [
        'base_url' => 'https://sb.example/api///', 'login' => '  user ', 'api_key' => " key\n",
        'timeout' => 0, 'retry_times' => 0, 'retry_sleep_ms' => -5,
    ]]);
    $config = SprintboxConfig::fromConfig();

    expect($config->baseUrl)->toBe('https://sb.example/api')->and($config->login)->toBe('user')->and($config->apiKey)->toBe('key')
        ->and($config->timeout)->toBe(1)->and($config->retryTimes)->toBe(1)->and($config->retrySleepMs)->toBe(0);

    Http::fake(['https://sb.example/api/boxes/list' => Http::response(['data' => [], 'error' => null])]);
    expect(SprintboxClient::fromConfig()->boxes()->list())->toBe([]);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('AUTH-LOGIN', 'user') && $request->hasHeader('AUTH-KEY', 'key'));

    config(['services.sprintbox' => 'broken']);
    expect(fn () => SprintboxConfig::fromConfig())->toThrow(SprintboxException::class, 'credentials');
    expect(fn () => new SprintboxConfig('', 'l', 'k'))->toThrow(SprintboxException::class, 'base URL');
});

test('DtoCast приводит скаляры и подставляет значения по умолчанию', function (): void {
    expect(DtoCast::str('a'))->toBe('a')->and(DtoCast::str(5))->toBe('5')->and(DtoCast::str(1.5))->toBe('1.5')
        ->and(DtoCast::str([], 'dflt'))->toBe('dflt')->and(DtoCast::str(null))->toBe('');
    expect(DtoCast::int(7))->toBe(7)->and(DtoCast::int('8'))->toBe(8)->and(DtoCast::int('x', 3))->toBe(3);
    expect(DtoCast::float(1.5))->toBe(1.5)->and(DtoCast::float(2))->toBe(2.0)->and(DtoCast::float('2.5'))->toBe(2.5)
        ->and(DtoCast::float('x', 9.0))->toBe(9.0);
});
