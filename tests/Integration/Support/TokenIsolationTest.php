<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Process\Process;
use Tests\Support\Postgres\ConcurrentTransactions;
use Tests\Support\ProcessCore\RedisFixtures;
use Tests\Support\TestIdentity;

pest()->group('faults');

test('Integration scenario работает в базе, которую называет identity процесса', function (): void {
    $identity = TestIdentity::fromEnvironment();

    expect(DB::scalar('SELECT current_database()'))->toBe($identity->database())
        ->and(config('database.redis.options.prefix'))->toBe($identity->redisPrefix())
        ->and(config('horizon.prefix'))->toBe($identity->horizonPrefix());
});

test('OS-процессы сценария видят ту же базу, что и родитель', function (): void {
    $identity = TestIdentity::fromEnvironment();

    $worker = ConcurrentTransactions::execute("return ['database' => \\Illuminate\\Support\\Facades\\DB::scalar('SELECT current_database()')];");
    expect($worker['database'])->toBe($identity->database());

    $runtime = new Process([PHP_BINARY, 'tests/Support/ProcessCore/artisan.php', 'db:show', '--json'], base_path());
    $runtime->setTimeout(60)->mustRun();
    $shown = json_decode($runtime->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    expect($shown['platform']['config']['database'])->toBe($identity->database());
});

test('сброс Redis стирает только ключи своего namespace', function (): void {
    $foreign = 'agelto_core_test_tforeign'.bin2hex(random_bytes(4)).':probe';
    $client = Redis::connection()->client();
    expect($client)->toBeInstanceOf(\Redis::class);
    Redis::connection()->set('probe', '1');
    $client->rawCommand('SET', $foreign, '1');

    try {
        RedisFixtures::reset();

        expect(Redis::connection()->exists('probe'))->toBe(0)
            ->and($client->rawCommand('EXISTS', $foreign))->toBe(1);
    } finally {
        $client->rawCommand('DEL', $foreign);
    }
});
