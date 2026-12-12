<?php

declare(strict_types=1);

use BrowseHub\Application\Sync\WorkstationSyncService;
use BrowseHub\Configuration\BrowseHubOptions;
use BrowseHub\Database\SchemaTables;
use Illuminate\Support\Facades\DB;

test('прокси Centrifugo требует собственный ключ и действующий токен станции', function (): void {
    $sync = app(WorkstationSyncService::class);
    $station = $sync->registerWorkstation('ws-centrifugo-connect');
    config()->set('browsehub.centrifugo.proxy_token', 'test-control-proxy');
    app()->forgetInstance(BrowseHubOptions::class);

    $path = '/api/browsehub/v1/centrifugo/connect';
    $this->postJson($path, headers: ['Authorization' => 'Bearer '.$station['token']])->assertForbidden();
    $this->postJson($path, headers: ['X-BrowseHub-Control-Proxy' => 'test-control-proxy'])
        ->assertOk()->assertJsonPath('error.code', 103);
    $this->postJson($path, headers: [
        'X-BrowseHub-Control-Proxy' => 'test-control-proxy',
        'Authorization' => 'Bearer '.$station['token'],
    ])->assertOk()->assertJsonPath('result.user', $station['workstation_id']);
});

test('push подписывает станцию только на её каналы и сохраняет отзыв вместе с изменением', function (): void {
    config()->set('browsehub.centrifugo.push_enabled', false);
    app()->forgetInstance(BrowseHubOptions::class);
    $sync = app(WorkstationSyncService::class);
    $station = $sync->registerWorkstation('ws-centrifugo-push');
    $id = $station['workstation_id'];
    $sync->bindProfile($id, 'direct-profile', null);
    config()->set('browsehub.centrifugo.proxy_token', 'test-control-proxy');
    config()->set('browsehub.centrifugo.push_enabled', true);
    app()->forgetInstance(BrowseHubOptions::class);
    // У ранее созданного ControlOutbox сохраняется снимок CentrifugoOptions без push.
    $sync = app(WorkstationSyncService::class);

    $browseHubChannel = 'browsehub:#'.$id;
    $desktopChannel = 'desktop:#'.$id;
    $path = '/api/browsehub/v1/centrifugo/connect';
    $headers = ['X-BrowseHub-Control-Proxy' => 'test-control-proxy', 'Authorization' => 'Bearer '.$station['token']];
    $this->postJson($path, ['channels' => ['browsehub:#other-station']], $headers)
        ->assertOk()->assertExactJson([
            'result' => [
                'user' => $id,
                'subs' => [
                    $browseHubChannel => [],
                    $desktopChannel => [],
                ],
            ],
        ]);

    $outboxTable = SchemaTables::table('control_outbox');
    $publication = DB::table($outboxTable)
        ->where('method', 'broadcast')
        ->whereRaw("payload->'channels' @> ?::jsonb", [json_encode([$browseHubChannel], JSON_THROW_ON_ERROR)]);
    DB::beginTransaction();
    try {
        $sync->setProfilesDesiredRunning($id, true);
        expect($publication->count())->toBe(1);
    } finally {
        DB::rollBack();
    }
    expect($publication->count())->toBe(0);

    $sync->setProfilesDesiredRunning($id, true);
    $sync->disableWorkstation($id);
    $this->postJson($path, [], $headers)->assertOk()->assertJsonPath('error.code', 103);
    $revocation = DB::table($outboxTable)->where('method', 'disconnect')->whereRaw("payload->>'user' = ?", [$id]);
    try {
        expect(json_decode((string) $publication->value('payload'), true, flags: JSON_THROW_ON_ERROR))
            ->toBe([
                'data' => ['type' => 'sync_required', 'reason' => 'desired_running_updated'],
                'channels' => [$browseHubChannel, $desktopChannel],
            ])
            ->and($revocation->count())->toBe(1);
    } finally {
        $publication->delete();
        $revocation->delete();
    }
});

test('RPC возвращает конфигурацию станции и проверяет аренду через действующий HTTP контракт', function (): void {
    $sync = app(WorkstationSyncService::class);
    $station = $sync->registerWorkstation('ws-centrifugo-rpc');
    $other = $sync->registerWorkstation('ws-centrifugo-other');
    config()->set('browsehub.centrifugo.proxy_token', 'test-control-proxy');
    config()->set('services.desktop_centrifugo.proxy_token', 'test-control-proxy');
    app()->forgetInstance(BrowseHubOptions::class);

    $headers = [
        'X-Desktop-Control-Proxy' => 'test-control-proxy',
        'Authorization' => 'Bearer '.$station['token'],
    ];
    $path = '/api/desktop/v1/centrifugo/rpc';
    $config = ['user' => $station['workstation_id'], 'method' => 'desktop:config'];

    $this->postJson($path, ['user' => $station['workstation_id'], 'method' => 'browsehub:config'], $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.workstation.id', $station['workstation_id']);
    $this->postJson($path, $config, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 200)
        ->assertJsonPath('result.data.body.workstation_id', $station['workstation_id']);
    $this->postJson($path, ['user' => $other['workstation_id']] + $config, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 401);
    $this->postJson($path, ['method' => 'desktop:next'] + $config, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 422)
        ->assertJsonValidationErrors(['profile_name', 'route_profile_key'], 'result.data.body.errors');
    $this->postJson($path, ['method' => 'desktop:upload'] + $config, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 404);

    $sync->disableWorkstation($station['workstation_id']);
    $this->postJson($path, $config, $headers)->assertOk()
        ->assertJsonPath('result.data.status', 401);
});
