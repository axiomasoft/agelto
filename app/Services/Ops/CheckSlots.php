<?php

declare(strict_types=1);

namespace App\Services\Ops;

use App\Models\Ops\CheckSlot;
use App\Services\Ops\Data\Checker;
use App\Services\Ops\Data\CheckResult;
use App\Services\Ops\Data\LeaseBudget;
use App\Services\Ops\Data\Mode;
use App\Services\Ops\Data\Policy;
use App\Services\Ops\Data\Slot;
use App\Support\Database\SqlRow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;
use RuntimeException;

final readonly class CheckSlots
{
    public function __construct(private IncidentLifecycle $incidents) {}

    public static function now(): CarbonImmutable
    {
        $time = SqlRow::one('SELECT clock_timestamp() AS current_time_utc')?->string('current_time_utc');

        return CarbonImmutable::parse($time ?? throw new RuntimeException('Missing database clock'))->utc();
    }

    public function claim(string $environment, Checker $checker, CarbonImmutable $at, Policy $policy, bool $dryRun = false): ?Slot
    {
        if ($policy->mode === Mode::Off && ! $dryRun) {
            return null;
        }
        if ($policy->mode === Mode::Shadow) {
            $environment = 'shadow:'.$environment;
        }
        $period = $policy->period($checker);
        $scheduled = CarbonImmutable::createFromTimestampUTC(intdiv($at->getTimestamp(), $period) * $period);

        return DB::transaction(function () use ($environment, $checker, $at, $scheduled, $policy, $period, $dryRun): ?Slot {
            if (! $dryRun) {
                $this->lock($environment, $checker);
            }

            $checks = CheckSlot::query()->where('environment', $environment)->where('checker', $checker->value);
            $previous = (clone $checks)->where('scheduled_for', '<', $scheduled)->latest('scheduled_for')->first();
            $gap = $previous !== null && ($previous->status !== 'completed'
                || $previous->policy_version !== $policy->version()
                || ! $previous->scheduled_for->addSeconds($period)->equalTo($scheduled));
            $history = $gap ? [] : ($previous->results ?? []);

            if ($dryRun) {
                return new Slot(environment: $environment, checker: $checker, asOf: $at, policy: $policy, previous: $history, token: null);
            }

            $latest = $checks->latest('scheduled_for')->lockForUpdate()->first();
            $now = self::now();
            if ($latest !== null && $latest->scheduled_for->gte($scheduled)) {
                if ($latest->scheduled_for->gt($scheduled) || $latest->status === 'completed' || $latest->lease_until->gt($now)) {
                    return null;
                }
                $row = $latest;
            } else {
                $row = new CheckSlot;
                $row->environment = $environment;
                $row->checker = $checker;
                $row->scheduled_for = $scheduled;
            }
            $row->status = 'running';
            $row->policy_version = $policy->version();
            $row->token = (string) Str::uuid();
            $row->as_of = $at;
            $row->lease_until = $now->addSeconds(LeaseBudget::supervisor());
            $row->gap = $gap;
            $row->saveOrFail();

            return new Slot(environment: $environment, checker: $checker, asOf: $at, policy: $policy, previous: $history, token: $row->token);
        });
    }

    /** @param list<CheckResult> $results */
    public function complete(Slot $slot, array $results, int $durationMs): bool
    {
        if ($slot->token === null) {
            throw new LogicException('Dry run has no lease.');
        }

        return DB::transaction(function () use ($slot, $results, $durationMs): bool {
            $this->lock($slot->environment, $slot->checker);
            $row = CheckSlot::query()->where('environment', $slot->environment)
                ->where('checker', $slot->checker->value)->latest('scheduled_for')->lockForUpdate()->first();
            if ($row === null || $row->token !== $slot->token || $row->status !== 'running'
                || $row->policy_version !== $slot->policy->version() || $row->lease_until->lte(self::now())) {
                return false;
            }

            $snapshot = [];
            foreach ($results as $result) {
                $key = $result->fingerprint($slot->environment);
                if (isset($snapshot[$key]) || ! $result->asOf->equalTo($slot->asOf)) {
                    throw new LogicException('Duplicate scope or mismatched observation time.');
                }
                $this->incidents->record($slot->environment, $result, $slot->policy, isset($slot->previous[$key]));
                $previous = $slot->previous[$key] ?? null;
                $snapshot[$key] = $result->jsonSerialize() + [
                    'last_valid_at' => $result->status->observed() ? $result->asOf->toISOString()
                        : (is_array($previous) ? ($previous['last_valid_at'] ?? null) : null),
                ];
            }

            $updated = CheckSlot::query()->whereKey($row->id)->where('token', $slot->token)
                ->whereRaw('lease_until > clock_timestamp()')->update([
                    'status' => 'completed', 'duration_ms' => $durationMs,
                    'results' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'finished_at' => DB::raw('clock_timestamp()'),
                ]);
            if ($updated !== 1) {
                throw new RuntimeException('Supervisor lease expired during commit.');
            }

            return true;
        });
    }

    private function lock(string $environment, Checker $checker): void
    {
        DB::statement("SET LOCAL lock_timeout = '200ms'");
        DB::statement("SET LOCAL statement_timeout = '2s'");
        DB::selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', ['ops:'.$environment.':'.$checker->value]);
    }
}
