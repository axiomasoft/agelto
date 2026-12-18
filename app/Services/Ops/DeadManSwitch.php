<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Services\Ops\Data\CheckResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class DeadManSwitch
{
    /** @param array<string, list<CheckResult>> $report */
    public function supervisor(array $report): void
    {
        // One endpoint covers the entire pass. A receiver may ignore every header.
        foreach ($report as $results) {
            if ($results === [] || array_any($results, static fn (CheckResult $result): bool => ! $result->status->observed())) {
                return;
            }
        }
        if ($report !== []) {
            $this->ping('dead_man_url', ['X-Ops-Completed' => implode(',', array_keys($report))]);
        }
    }

    public function sender(int $oldestCriticalSeconds): void
    {
        if ($oldestCriticalSeconds < 300) {
            $this->ping('delivery_heartbeat_url', ['X-Ops-Oldest-Critical-Seconds' => (string) $oldestCriticalSeconds]);
        }
    }

    /** @param array<string, string> $headers */
    private function ping(string $key, array $headers): void
    {
        $url = config('ops.'.$key);
        if (! is_string($url) || trim($url) === '') {
            return;
        }

        try {
            if (filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https'
                && parse_url($url, PHP_URL_USER) === null
                && Http::withHeaders($headers)->withOptions(['proxy' => ''])->withoutRedirecting()
                    ->connectTimeout(2)->timeout(4)->get($url)->successful()) {
                return;
            }
        } catch (Throwable) {
            // The exception may contain a private monitor URL.
        }

        Log::warning('Ops heartbeat failed', ['setting' => $key]);
    }
}
