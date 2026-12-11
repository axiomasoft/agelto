<?php

declare(strict_types=1);

use App\Integrations\Sprintbox\SprintboxClient;
use App\Integrations\Sprintbox\SprintboxConfig;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

test('sprintbox:boxes show и list --json не печатают пароли VNC и другие секреты', function (): void {
    app()->instance(SprintboxClient::class, new SprintboxClient(new SprintboxConfig(
        baseUrl: 'https://api.from.sh/sprintbox', login: 'test-login', apiKey: 'test-key', retrySleepMs: 0,
    )));
    $box = ['name' => 'box-1', 'description' => 'spb', 'vnc_password' => 'vnc-secret-123', 'access' => ['root_password' => 'root-secret-456']];
    Http::fake([
        'https://api.from.sh/sprintbox/box/show' => Http::response(['data' => $box, 'error' => null]),
        'https://api.from.sh/sprintbox/boxes/list' => Http::response(['data' => ['box-1' => $box], 'error' => null]),
    ]);

    foreach ([['action' => 'show', 'target' => 'box-1'], ['action' => 'list', '--json' => true]] as $arguments) {
        expect(Artisan::call('sprintbox:boxes', $arguments))->toBe(0);
        expect(Artisan::output())->toContain('"name": "box-1"', '"vnc_password": "***"')
            ->not->toContain('vnc-secret-123')
            ->not->toContain('root-secret-456');
    }
});
