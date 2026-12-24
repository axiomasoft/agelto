<?php

declare(strict_types=1);

use App\Services\Procurement\Process\Infrastructure\ProcessLog;
use Illuminate\Support\Facades\Log;

test('identical daemon retries are counted separately from other work without disclosing messages', function (): void {
    Log::spy();
    $error = new RuntimeException('private payload');
    for ($i = 0; $i < 1002; $i++) {
        ProcessLog::daemonError('reconcile', 'fixture_failure', $error, ['work_id' => 'first']);
    }
    ProcessLog::daemonError('reconcile', 'fixture_failure', $error, ['work_id' => 'second']);
    Log::shouldHaveReceived('log')->times(3);
    Log::shouldHaveReceived('log')->with('error', 'process.daemon_error',
        Mockery::on(fn (array $context): bool => ! str_contains(json_encode($context, JSON_THROW_ON_ERROR), 'private payload')
            && $context['work_id'] === 'first' && ($context['suppressed_repeats'] ?? 0) === 1000))->once();
    Log::shouldHaveReceived('log')->with('error', 'process.daemon_error',
        Mockery::on(fn (array $context): bool => $context['work_id'] === 'second'))->once();
});
