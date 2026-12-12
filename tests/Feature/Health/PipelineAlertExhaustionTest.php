<?php

declare(strict_types=1);

use App\Exceptions\Procurement\Ai\NoSelectableLlmAccounts;
use App\Notifications\PipelineAlert;
use App\Notifications\TelegramLlmAlertNotifier;
use App\Services\Procurement\Extraction\Orchestration\AnalysisFeederBackoff;
use App\Services\Procurement\Process\Contracts\ProcessClock;
use ControLlm\Errors\OperationDenied;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

test('логирование 1000 локальных отказов и часа недоступности всех аккаунтов остаётся в пределах 1 МБ', function (): void {
    $directory = sys_get_temp_dir().'/agelto-alert-test-'.bin2hex(random_bytes(12));
    File::makeDirectory($directory, 0700);
    $channels = ['alerts', 'process', 'system_warnings', 'network'];
    config([
        'testing.log_root' => $directory,
        'services.telegram.bot_token' => null,
        'services.telegram.chat_id' => null,
        'cache.default' => 'array',
    ]);
    foreach ($channels as $channel) {
        expect(config("logging.channels.{$channel}.days"))->toBeIn([1, 2, 3]);
        config(["logging.channels.{$channel}.level" => 'warning']);
        Log::forgetChannel($channel);
    }
    $key = TelegramLlmAlertNotifier::ALL_ROUTES_EXHAUSTED_KEY;
    Cache::forget("pipeline_alert:{$key}");
    $seconds = 0;
    $clock = Mockery::mock(ProcessClock::class);
    $clock->allows('monotonicNs')->andReturnUsing(static function () use (&$seconds): int {
        return $seconds * 1_000_000_000;
    });
    $backoff = new AnalysisFeederBackoff($clock);
    $alerts = new TelegramLlmAlertNotifier(new PipelineAlert);
    $failure = new OperationDenied('llm_all_routes_exhausted', previous: new NoSelectableLlmAccounts, retryAfterSeconds: 30);
    $pending = range(1, 1000);
    $attempts = 0;
    $start = now()->startOfSecond();
    try {
        $this->travelTo($start);
        $local = new OperationDenied('llm_all_routes_exhausted');
        foreach ($pending as $documentId) {
            $alerts->notifyAllRoutesExhausted(['account unavailable'], count($pending), null);
            $backoff->exhausted($local);
        }
        expect($backoff->paused())->toBeFalse();

        for ($seconds = 0; $seconds < 3600; $seconds++) {
            if ($backoff->paused()) {
                continue;
            }

            $this->travelTo($start->copy()->addSeconds($seconds));
            $attempts++;
            $alerts->notifyAllRoutesExhausted(['account unavailable'], count($pending), null);
            $backoff->exhausted($failure);
        }
        $bytes = 0;
        $logs = '';
        foreach (File::files($directory) as $file) {
            $bytes += $file->getSize();
            $logs .= $file->getContents();
        }

        // Every warning is mirrored once into system_warnings.
        expect($attempts)->toBe(120)
            ->and(substr_count($logs, 'PipelineAlert: Telegram канал не настроен'))->toBe(8)
            ->and(substr_count($logs, 'process.analysis_feeder_skipped'))->toBe(8)
            ->and($logs)->toContain('"route_denials":1030', '"route_denials":30')
            ->and($logs)->not->toContain('document_version_id')
            ->and($bytes)->toBeLessThan(1_000_000);

        // A successful next probe must not hide the rest of the last interval.
        $this->travelTo($start->copy()->addHour());
        $backoff->flushSummaryIfDue();
        foreach ($pending as $documentId) {
            $alerts->notifyAllRoutesRecovered('restored', 'fixture-model');
        }
        $complete = '';
        foreach (File::files($directory) as $file) {
            $complete .= $file->getContents();
        }
        preg_match_all('/"route_denials":(\d+)/', $complete, $matches);
        expect(array_sum($matches[1]))->toBe(2 * (count($pending) + $attempts))
            ->and(substr_count($complete, '[RESOLVED]'))->toBe(2)
            ->and(strlen($complete))->toBeLessThan(1_000_000);
    } finally {
        $this->travelBack();
        foreach ($channels as $channel) {
            Log::forgetChannel($channel);
        }
        File::deleteDirectory($directory);
    }
})->group('observability');
