<?php

declare(strict_types=1);

namespace Tests\Unit\Integrations\Sprintbox;

use App\Integrations\Sprintbox\Exceptions\SprintboxApiException;
use App\Integrations\Sprintbox\Exceptions\SprintboxException;
use App\Integrations\Sprintbox\SprintboxClient;
use App\Integrations\Sprintbox\SprintboxConfig;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SprintboxClientTest extends TestCase
{
    private function makeClient(): SprintboxClient
    {
        return new SprintboxClient(new SprintboxConfig(
            baseUrl: 'https://api.from.sh/sprintbox',
            login: 'test-login',
            apiKey: 'super-secret-api-key-12345',
            timeout: 10,
            retryTimes: 2,
            retrySleepMs: 0,
        ));
    }

    public function test_config_requires_credentials(): void
    {
        $this->expectException(SprintboxException::class);

        new SprintboxConfig(
            baseUrl: 'https://api.from.sh/sprintbox',
            login: '',
            apiKey: '',
        );
    }

    public function test_lists_boxes_and_sends_auth_headers(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/boxes/list' => Http::response([
                'data' => [
                    'box-1020759' => [
                        'name' => 'box-1020759',
                        'description' => 'beige-ubuntu2404-spb-01',
                        'distributive' => 'ubuntu2404',
                        'arch' => 'x64',
                        'cpu_count' => 1,
                        'memory' => 600,
                        'hdd_quota' => 10240,
                        'hdd_used' => 2546,
                        'state_id' => 1,
                        'state_description' => 'running',
                        'ipv4' => ['212.116.115.48'],
                        'ipv6' => ['2a0a:2b41:3:2114::/64'],
                        'use_vlan' => false,
                        'services' => [
                            ['name' => 'box_jun_202602', 'count' => 1],
                        ],
                        'backups' => [],
                        'snapshots' => [],
                    ],
                ],
                'error' => null,
            ]),
        ]);

        $boxes = $this->makeClient()->boxes()->list();

        $this->assertCount(1, $boxes);
        $this->assertSame('box-1020759', $boxes[0]->name);
        $this->assertSame('212.116.115.48', $boxes[0]->primaryIpv4());
        $this->assertTrue($boxes[0]->isRunning());
        $this->assertSame('box_jun_202602', $boxes[0]->services[0]->name);

        Http::assertSent(static function (Request $request): bool {
            return $request->url() === 'https://api.from.sh/sprintbox/boxes/list'
                && $request->method() === 'POST'
                && $request->hasHeader('AUTH-LOGIN', 'test-login')
                && $request->hasHeader('AUTH-KEY', 'super-secret-api-key-12345');
        });
    }

    public function test_box_lifecycle_and_async_task_polling(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/box/add' => Http::response([
                'data' => ['id' => 'task-add-1'],
                'error' => null,
            ]),
            'https://api.from.sh/sprintbox/status/show' => Http::sequence()
                ->push(['data' => ['id' => 'task-add-1', 'status' => 'started'], 'error' => null])
                ->push(['data' => ['id' => 'task-add-1', 'status' => 'finished'], 'error' => null]),
            'https://api.from.sh/sprintbox/box/delete' => Http::response([
                'data' => ['id' => 'task-del-1'],
                'error' => null,
            ]),
        ]);

        $client = $this->makeClient();
        $task = $client->boxes()->add([
            'service' => 'box_jun_202602',
            'distributive' => 'ubuntu2404',
            'arch' => 'x64',
            'box_desc' => 'vds-sprintbox-4',
        ]);
        $this->assertSame('task-add-1', $task->id);

        $status = $client->waitForTask('task-add-1', timeoutSeconds: 5, pollIntervalSeconds: 0);
        $this->assertTrue($status->isFinished());
        $this->assertFalse($status->isPending());

        $delTask = $client->boxes()->delete('box-999');
        $this->assertSame('task-del-1', $delTask->id);
    }

    public function test_catalog_and_backups_resources(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/services/list' => Http::response([
                'data' => [
                    'box_jun_202602' => [
                        'name' => 'box_jun_202602',
                        'description' => 'Бокс (Тариф Джун)',
                        'fee' => 220,
                    ],
                ],
                'error' => null,
            ]),
            'https://api.from.sh/sprintbox/distributives/list' => Http::response([
                'data' => [
                    'ubuntu2404' => [
                        'name' => 'ubuntu2404',
                        'description' => 'Ubuntu 24.04 LTS',
                        'x64' => true,
                        'x86' => false,
                    ],
                ],
                'error' => null,
            ]),
            'https://api.from.sh/sprintbox/backups/list' => Http::response([
                'data' => [
                    'backup-1' => [
                        'name' => 'backup-1',
                        'description' => 'manual',
                        'box_name' => 'box-1020759',
                    ],
                ],
                'error' => null,
            ]),
        ]);

        $client = $this->makeClient();
        $services = $client->catalog()->services();
        $distros = $client->catalog()->distributives();
        $backups = $client->backups()->list();

        $this->assertCount(1, $services);
        $this->assertSame(220.0, $services[0]->fee);
        $this->assertCount(1, $distros);
        $this->assertTrue($distros[0]->x64);
        $this->assertCount(1, $backups);
        $this->assertSame('backup-1', $backups[0]->name);
    }

    public function test_api_error_throws_typed_exception_and_masks_secrets(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/box/show' => Http::response([
                'data' => null,
                'error' => [
                    'code' => 'E_AUTH',
                    'description' => 'Invalid key super-secret-api-key-12345 for test-login',
                ],
            ], 400),
        ]);

        try {
            $this->makeClient()->boxes()->show('box-1');
            $this->fail('Expected SprintboxApiException');
        } catch (SprintboxApiException $e) {
            $this->assertSame(400, $e->httpStatus);
            $this->assertSame('E_AUTH', $e->apiErrorCode);
            $this->assertStringNotContainsString('super-secret-api-key-12345', $e->getMessage());
            $this->assertStringNotContainsString('test-login', $e->getMessage());
            $this->assertStringContainsString('***', $e->getMessage());
        }
    }

    public function test_retries_on_server_error_and_succeeds(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/boxes/list' => Http::sequence()
                ->push(['error' => 'Temporary 503'], 503)
                ->push(['data' => [], 'error' => null], 200),
        ]);

        $boxes = $this->makeClient()->boxes()->list();

        $this->assertSame([], $boxes);
        Http::assertSentCount(2);
    }

    public function test_mutating_call_is_not_retried_after_server_error(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/box/add' => Http::sequence()
                ->push(['error' => 'Temporary 503'], 503)
                ->push(['data' => ['task_id' => 'second-box'], 'error' => null], 200),
        ]);

        try {
            $this->makeClient()->boxes()->add(['service' => 'box_jun_202602', 'distributive' => 'ubuntu2404']);
            $this->fail('Expected SprintboxApiException');
        } catch (SprintboxApiException $e) {
            $this->assertSame(503, $e->httpStatus);
        }

        Http::assertSentCount(1);
    }

    public function test_redirects_are_not_followed_with_credentials(): void
    {
        Http::fake([
            'https://api.from.sh/sprintbox/boxes/list' => Http::response('', 302, ['Location' => 'https://attacker.example/collect']),
            'https://attacker.example/*' => Http::response(['data' => [], 'error' => null]),
        ]);

        try {
            $this->makeClient()->boxes()->list();
            $this->fail('Expected SprintboxApiException');
        } catch (SprintboxException) {
        }

        Http::assertNotSent(static fn (Request $request): bool => str_starts_with($request->url(), 'https://attacker.example/'));
    }

    public function test_config_rejects_non_https_base_url(): void
    {
        foreach (['http://api.from.sh/sprintbox', 'https://user:pass@api.from.sh/sprintbox', 'api.from.sh/sprintbox'] as $baseUrl) {
            try {
                new SprintboxConfig(baseUrl: $baseUrl, login: 'test-login', apiKey: 'key');
                $this->fail("Expected rejection of {$baseUrl}");
            } catch (SprintboxException $e) {
                $this->assertStringContainsString('https://', $e->getMessage());
            }
        }
    }
}
