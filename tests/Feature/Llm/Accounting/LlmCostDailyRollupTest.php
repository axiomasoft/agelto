<?php

declare(strict_types=1);

use App\Repositories\Llm\CostDailyRepository;
use Carbon\CarbonImmutable;
use ControLlm\Infrastructure\Eloquent\LlmAccount;
use ControLlm\Infrastructure\Eloquent\Provider;
use ControLlm\Infrastructure\Repositories\Request\FinancialReservationRepository;
use Database\Seeders\LlmCatalogSeeder;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\Support\ProcessCore\FinancialFixtures;

/**
 * Вспомогательная вставка физического вызова в `llm_provider_calls` с привязкой к запросу и резерву.
 *
 * @param  array<string, mixed>  $contextJson
 * @param  array<string, int|bool>|null  $usage
 */
function insertRollupCallFixture(
    Provider $provider,
    string $budgetAccountId,
    string $periodId,
    string $model,
    CarbonImmutable $sentAt,
    ?CarbonImmutable $responseAt,
    ?array $usage,
    string $usageStatus = 'known',
    ?string $costActualUsd = '0.00000000',
    ?string $settledAmountUsd = null,
    string $outcome = 'success',
    array $contextJson = [],
): string {
    $logicalId = (string) Str::uuid7();
    $physicalId = (string) Str::uuid7();
    $reservationId = (string) Str::uuid7();
    $receiptId = (string) Str::uuid7();

    $settled = $settledAmountUsd ?? $costActualUsd;
    $reservationState = $settled !== null ? 'settled' : 'reserved';
    $upperBound = $settled !== null && bccomp($settled, '1.00000000', 8) > 0 ? $settled : '1.00000000';

    DB::transaction(static function () use (
        $logicalId,
        $physicalId,
        $reservationId,
        $receiptId,
        $provider,
        $budgetAccountId,
        $periodId,
        $model,
        $sentAt,
        $responseAt,
        $usage,
        $usageStatus,
        $costActualUsd,
        $settled,
        $reservationState,
        $upperBound,
        $outcome,
        $contextJson,
    ): void {
        DB::insert(
            'INSERT INTO llm_provider_requests
             (logical_request_id, logical_key, recipe_hash, input_hash, purpose, semantic_reask_ordinal, replay_intent_id, state, request_epoch, consumer_correlation_id, context_json, context_schema_version, max_physical_attempts)
             VALUES (?, decode(?, \'hex\'), decode(?, \'hex\'), decode(?, \'hex\'), \'generate\', 0, ?, \'completed\', 1, ?, ?::jsonb, 1, 3)',
            [
                $logicalId,
                hash('sha256', 'rollup-logical:'.$logicalId),
                hash('sha256', 'rollup-recipe:'.$logicalId),
                hash('sha256', 'rollup-input:'.$logicalId),
                (string) Str::uuid7(),
                'rollup-corr:'.$logicalId,
                json_encode($contextJson, JSON_THROW_ON_ERROR),
            ],
        );

        DB::insert(
            'INSERT INTO llm_provider_calls
             (physical_call_id, logical_request_id, ordinal, provider_id, account_id, api_surface, model, request_epoch, owner_attempt_id, owner_work_generation, send_authorization_token, send_claimed_at, sent_at, response_at, usage_status, usage, usage_schema_version, cost_estimate, cost_actual, receipt_id, receipt_state, receipt_upload_key, receipt_disk, reservation_id, outcome)
             VALUES (?, ?, 1, ?, ?, \'v1\', ?, 1, ?, 1, ?, ?::timestamptz, ?::timestamptz, ?::timestamptz, ?, ?::jsonb, ?, ?, ?, ?, \'pending\', ?, \'local\', ?, ?)',
            [
                $physicalId,
                $logicalId,
                $provider->id,
                $budgetAccountId,
                $model,
                (string) Str::uuid7(),
                (string) Str::uuid7(),
                $sentAt->toIso8601String(),
                $sentAt->toIso8601String(),
                $responseAt?->toIso8601String(),
                $usageStatus,
                $usage !== null ? json_encode($usage, JSON_THROW_ON_ERROR) : null,
                $usage !== null ? 1 : null,
                $upperBound,
                $costActualUsd,
                $receiptId,
                'llm/receipts/'.$physicalId.'/response',
                $reservationId,
                $outcome,
            ],
        );

        DB::insert(
            'INSERT INTO llm_budget_reservations
             (id, operation_id, period_id, upper_bound, state, settled_amount, pricing_snapshot, pricing_snapshot_schema_version)
             VALUES (?, ?, ?, ?, ?, ?, \'{}\'::jsonb, 1)',
            [
                $reservationId,
                $physicalId,
                $periodId,
                $upperBound,
                $reservationState,
                $settled,
            ],
        );
    });

    return $physicalId;
}

test('llm:cost:rollup-daily агрегирует токены и стоимость для metered_api, оставляет cost_micros=NULL для subscription_quota и пропускает response_at IS NULL', function (): void {
    FinancialFixtures::reset();
    DB::table('llm_cost_daily')->delete();
    (new LlmCatalogSeeder)->run();

    $openai = Provider::query()->where('code', 'openai')->sole();
    $gemini = Provider::query()->where('code', 'gemini')->sole();
    $agenthub = Provider::query()->where('code', 'agenthub')->sole();

    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('rollup-openai', 'USD', 1, null, 'test', 'M2.4 rollup');
    $periodOpenAi = $finance->openPeriod('rollup-openai', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '500');
    $finance->configureAccount('rollup-gemini', 'USD', 1, null, 'test', 'M2.4 rollup');
    $periodGemini = $finance->openPeriod('rollup-gemini', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '500');
    $finance->configureAccount('rollup-sub', 'USD', 1, null, 'test', 'M2.4 rollup');
    $periodSub = $finance->openPeriod('rollup-sub', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '500');

    $subAccount = LlmAccount::query()->create([
        'provider_id' => $agenthub->id,
        'execution_via' => 'agenthub_cli',
        'label' => 'agenthub-sub-rollup',
        'budget_account_id' => 'rollup-sub',
        'billing_mode' => 'subscription_quota',
        'billing_tier' => 'subscription_paid',
    ]);

    $day = CarbonImmutable::parse('2026-12-20T00:00:00Z');

    // 1. Два metered_api вызова OpenAI в день 2026-12-20 (включая cached_input, cache_write_30m, thinking).
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-openai',
        periodId: $periodOpenAi,
        model: 'gpt-6.1-terra',
        sentAt: $day->addHours(9),
        responseAt: $day->addHours(9)->addSeconds(5),
        usage: [
            'uncached_input' => 1000,
            'cached_input' => 250,
            'cache_write_30m' => 50,
            'output' => 300,
            'thinking' => 100,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: '0.12500000',
        contextJson: ['billing_mode' => 'metered_api'],
    );
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-openai',
        periodId: $periodOpenAi,
        model: 'gpt-6.1-terra',
        sentAt: $day->addHours(18),
        responseAt: $day->addHours(18)->addSeconds(4),
        usage: [
            'uncached_input' => 2000,
            'cached_input' => 0,
            'output' => 500,
            'thinking' => 0,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: null,
        settledAmountUsd: '0.37500000',
        contextJson: ['options' => ['billing_mode' => 'metered_api']],
    );

    // 2. Вызовы subscription_quota (через context_json и через catalog_account_id -> llm_accounts):
    // даже при ненулевом cost_actual в БД cost_micros в витрине обязан быть NULL!
    insertRollupCallFixture(
        provider: $agenthub,
        budgetAccountId: 'rollup-sub',
        periodId: $periodSub,
        model: 'codex-cli',
        sentAt: $day->addHours(10),
        responseAt: $day->addHours(10)->addSeconds(12),
        usage: [
            'uncached_input' => 4000,
            'cached_input' => 1000,
            'output' => 800,
            'thinking' => 200,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: '0.50000000',
        contextJson: ['billing_mode' => 'subscription_quota'],
    );
    insertRollupCallFixture(
        provider: $agenthub,
        budgetAccountId: 'rollup-sub',
        periodId: $periodSub,
        model: 'codex-cli',
        sentAt: $day->addHours(11),
        responseAt: $day->addHours(11)->addSeconds(8),
        usage: [
            'uncached_input' => 500,
            'cached_input' => 0,
            'output' => 150,
            'thinking' => 50,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: '0.25000000',
        contextJson: ['catalog_account_id' => $subAccount->id],
    );

    // 3. Незавершённый вызов с response_at IS NULL — не должен ломать rollup и не должен попадать в день.
    insertRollupCallFixture(
        provider: $gemini,
        budgetAccountId: 'rollup-gemini',
        periodId: $periodGemini,
        model: 'gemini-4-neon',
        sentAt: $day->addHours(14),
        responseAt: null,
        usage: null,
        usageStatus: 'unknown',
        costActualUsd: null,
        settledAmountUsd: null,
        outcome: 'unknown',
        contextJson: ['billing_mode' => 'metered_api'],
    );

    // 4. Вызов not_sent (pre-send failure) — не должен попадать в агрегаты.
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-openai',
        periodId: $periodOpenAi,
        model: 'gpt-6.1-terra',
        sentAt: $day->addHours(15),
        responseAt: $day->addHours(15)->addSeconds(1),
        usage: null,
        usageStatus: 'known',
        costActualUsd: '0.00000000',
        outcome: 'not_sent',
        contextJson: ['billing_mode' => 'metered_api'],
    );

    // 5. Вызов следующего UTC-дня (2026-12-21) — не должен попадать в 2026-12-20.
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-openai',
        periodId: $periodOpenAi,
        model: 'gpt-6.1-terra',
        sentAt: $day->addDay()->addMinutes(5),
        responseAt: $day->addDay()->addMinutes(6),
        usage: [
            'uncached_input' => 9999,
            'cached_input' => 0,
            'output' => 999,
            'thinking' => 0,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: '9.99000000',
        contextJson: ['billing_mode' => 'metered_api'],
    );

    $this->artisan('llm:cost:rollup-daily', ['--date' => '2026-12-20'])
        ->assertSuccessful();

    $rows = DB::table('llm_cost_daily')
        ->where('day', '2026-12-20')
        ->orderBy('provider')
        ->orderBy('model')
        ->orderBy('billing_mode')
        ->get();

    expect($rows)->toHaveCount(2);

    $subRow = $rows->firstWhere('billing_mode', 'subscription_quota');
    expect($subRow)->not->toBeNull()
        ->and($subRow->provider)->toBe('agenthub')
        ->and($subRow->model)->toBe('codex-cli')
        ->and((int) $subRow->calls_count)->toBe(2)
        ->and((int) $subRow->input_tokens)->toBe(5500)
        ->and((int) $subRow->output_tokens)->toBe(1200)
        ->and($subRow->cost_micros)->toBeNull();

    $meteredRow = $rows->firstWhere('billing_mode', 'metered_api');
    expect($meteredRow)->not->toBeNull()
        ->and($meteredRow->provider)->toBe('openai')
        ->and($meteredRow->model)->toBe('gpt-6.1-terra')
        ->and((int) $meteredRow->calls_count)->toBe(2)
        ->and((int) $meteredRow->input_tokens)->toBe(3300)
        ->and((int) $meteredRow->output_tokens)->toBe(900)
        ->and((int) $meteredRow->cost_micros)->toBe(500_000);

    // Негативный инвариант БД: CHECK constraint запрещает ненулевой/не-NULL cost_micros для subscription_quota.
    expect(static fn () => DB::table('llm_cost_daily')->insert([
        'day' => '2026-12-19',
        'provider' => 'agenthub',
        'model' => 'codex-cli',
        'billing_mode' => 'subscription_quota',
        'calls_count' => 1,
        'input_tokens' => 10,
        'output_tokens' => 5,
        'cost_micros' => 100,
    ]))->toThrow(QueryException::class);

    // Повторный запуск на тот же день идемпотентен (0 дублей, идентичные суммы).
    $this->artisan('llm:cost:rollup-daily', ['--date' => '2026-12-20'])
        ->assertSuccessful();
    expect(DB::table('llm_cost_daily')->where('day', '2026-12-20')->count())->toBe(2);

    // После появления нового вызова в тот же день повторный rollup детерминированно пересчитывает агрегат.
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-openai',
        periodId: $periodOpenAi,
        model: 'gpt-6.1-terra',
        sentAt: $day->addHours(22),
        responseAt: $day->addHours(22)->addSeconds(2),
        usage: [
            'uncached_input' => 700,
            'cached_input' => 0,
            'output' => 100,
            'thinking' => 0,
            'cache_storage_token_hours' => 0,
            'unknown' => false,
        ],
        costActualUsd: '0.25000000',
        contextJson: ['billing_mode' => 'metered_api'],
    );

    $updated = app(CostDailyRepository::class)->rollupDate($day->toDateTimeImmutable());
    expect($updated)->toBe(2);

    $recalculated = DB::table('llm_cost_daily')
        ->where('day', '2026-12-20')
        ->where('provider', 'openai')
        ->where('model', 'gpt-6.1-terra')
        ->where('billing_mode', 'metered_api')
        ->sole();

    expect((int) $recalculated->calls_count)->toBe(3)
        ->and((int) $recalculated->input_tokens)->toBe(4000)
        ->and((int) $recalculated->output_tokens)->toBe(1000)
        ->and((int) $recalculated->cost_micros)->toBe(750_000);
});

test('параллельный запуск llm:cost:rollup-daily на один день идемпотентен без дублей и дедлоков', function (): void {
    // Фиксируем данные вне транзакции RefreshTestDatabase, чтобы два параллельных OS-процесса видели их одновременно.
    while (DB::transactionLevel() > 0) {
        DB::commit();
    }

    try {
        FinancialFixtures::reset();
        DB::table('llm_cost_daily')->delete();
        (new LlmCatalogSeeder)->run();

        $openai = Provider::query()->where('code', 'openai')->sole();
        $agenthub = Provider::query()->where('code', 'agenthub')->sole();
        $finance = app(FinancialReservationRepository::class);
        $finance->configureAccount('rollup-par-oai', 'USD', 1, null, 'test', 'M2.4 parallel');
        $periodOai = $finance->openPeriod('rollup-par-oai', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '500');
        $finance->configureAccount('rollup-par-sub', 'USD', 1, null, 'test', 'M2.4 parallel');
        $periodSub = $finance->openPeriod('rollup-par-sub', 'USD', '2026-01-01T00:00:00Z', '2027-01-01T00:00:00Z', '500');

        $day = CarbonImmutable::parse('2026-12-18T12:00:00Z');
        for ($i = 0; $i < 4; $i++) {
            insertRollupCallFixture(
                provider: $openai,
                budgetAccountId: 'rollup-par-oai',
                periodId: $periodOai,
                model: 'gpt-6.1-terra',
                sentAt: $day->addMinutes($i),
                responseAt: $day->addMinutes($i)->addSeconds(3),
                usage: [
                    'uncached_input' => 100,
                    'cached_input' => 50,
                    'output' => 40,
                    'thinking' => 10,
                    'cache_storage_token_hours' => 0,
                    'unknown' => false,
                ],
                costActualUsd: '0.02500000',
                contextJson: ['billing_mode' => 'metered_api'],
            );
            insertRollupCallFixture(
                provider: $agenthub,
                budgetAccountId: 'rollup-par-sub',
                periodId: $periodSub,
                model: 'codex-cli',
                sentAt: $day->addMinutes($i),
                responseAt: $day->addMinutes($i)->addSeconds(5),
                usage: [
                    'uncached_input' => 200,
                    'cached_input' => 0,
                    'output' => 80,
                    'thinking' => 20,
                    'cache_storage_token_hours' => 0,
                    'unknown' => false,
                ],
                costActualUsd: '0.00000000',
                contextJson: ['billing_mode' => 'subscription_quota'],
            );
        }

        $env = ['DB_DATABASE' => DB::connection()->getDatabaseName()];
        $p1 = new Process([PHP_BINARY, base_path('artisan'), 'llm:cost:rollup-daily', '--date=2026-12-18'], base_path(), $env);
        $p2 = new Process([PHP_BINARY, base_path('artisan'), 'llm:cost:rollup-daily', '--date=2026-12-18'], base_path(), $env);
        $p1->setTimeout(30)->start();
        $p2->setTimeout(30)->start();
        $p1->wait();
        $p2->wait();

        expect($p1->getExitCode())->toBe(0, $p1->getErrorOutput().$p1->getOutput())
            ->and($p2->getExitCode())->toBe(0, $p2->getErrorOutput().$p2->getOutput());

        $rows = DB::table('llm_cost_daily')->where('day', '2026-12-18')->get();
        expect($rows)->toHaveCount(2);

        $metered = $rows->firstWhere('billing_mode', 'metered_api');
        $sub = $rows->firstWhere('billing_mode', 'subscription_quota');
        expect((int) $metered->calls_count)->toBe(4)
            ->and((int) $metered->input_tokens)->toBe(600)
            ->and((int) $metered->output_tokens)->toBe(200)
            ->and((int) $metered->cost_micros)->toBe(100_000)
            ->and((int) $sub->calls_count)->toBe(4)
            ->and((int) $sub->input_tokens)->toBe(800)
            ->and((int) $sub->output_tokens)->toBe(400)
            ->and($sub->cost_micros)->toBeNull();
    } finally {
        DB::statement('TRUNCATE llm_cost_daily, llm_provider_requests, llm_provider_calls, llm_budget_reservations, llm_budget_periods, llm_budget_accounts CASCADE');
    }
});

test('llm:cost:rollup-daily поддерживает --days, валидирует аргументы, зарегистрирован в Schedule, не партиционирует llm_provider_calls и чисто откатывается через down()', function (): void {
    // 1. llm_provider_calls остаётся обычной непартиционированной таблицей (relkind = 'r', relispartition = false).
    $pgClass = DB::selectOne(
        "SELECT c.relkind, c.relispartition
         FROM pg_class c
         JOIN pg_namespace n ON n.oid = c.relnamespace
         WHERE n.nspname = 'public' AND c.relname = 'llm_provider_calls'",
    );
    expect($pgClass)->not->toBeNull()
        ->and($pgClass->relkind)->toBe('r')
        ->and((bool) $pgClass->relispartition)->toBeFalse();

    // 2. Валидация аргументов CLI.
    $this->artisan('llm:cost:rollup-daily', ['--date' => '2026-02-30'])->assertExitCode(2);
    $this->artisan('llm:cost:rollup-daily', ['--date' => 'invalid'])->assertExitCode(2);
    $this->artisan('llm:cost:rollup-daily', ['--days' => '0'])->assertExitCode(2);
    $this->artisan('llm:cost:rollup-daily', ['--days' => '367'])->assertExitCode(2);
    $this->artisan('llm:cost:rollup-daily', ['--date' => '2026-12-20', '--days' => '2'])->assertExitCode(2);

    // 3. Режим --days=2 пересчитывает вчера и сегодня (UTC).
    FinancialFixtures::reset();
    DB::table('llm_cost_daily')->delete();
    (new LlmCatalogSeeder)->run();
    $openai = Provider::query()->where('code', 'openai')->sole();
    $finance = app(FinancialReservationRepository::class);
    $finance->configureAccount('rollup-days', 'USD', 1, null, 'test', 'M2.4 --days');
    $period = $finance->openPeriod('rollup-days', 'USD', '2026-01-01T00:00:00Z', '2027-12-31T00:00:00Z', '500');

    $today = CarbonImmutable::now('UTC')->startOfDay();
    $yesterday = $today->subDay();

    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-days',
        periodId: $period,
        model: 'gpt-6.1-terra',
        sentAt: $yesterday->addHours(5),
        responseAt: $yesterday->addHours(5)->addSeconds(2),
        usage: ['uncached_input' => 100, 'cached_input' => 0, 'output' => 50, 'thinking' => 0, 'cache_storage_token_hours' => 0, 'unknown' => false],
        costActualUsd: '0.01000000',
        contextJson: ['billing_mode' => 'metered_api'],
    );
    insertRollupCallFixture(
        provider: $openai,
        budgetAccountId: 'rollup-days',
        periodId: $period,
        model: 'gpt-6.1-terra',
        sentAt: $today->addHours(1),
        responseAt: $today->addHours(1)->addSeconds(2),
        usage: ['uncached_input' => 200, 'cached_input' => 0, 'output' => 80, 'thinking' => 0, 'cache_storage_token_hours' => 0, 'unknown' => false],
        costActualUsd: '0.02000000',
        contextJson: ['billing_mode' => 'metered_api'],
    );

    $this->artisan('llm:cost:rollup-daily', ['--days' => '2'])
        ->assertSuccessful();

    expect(DB::table('llm_cost_daily')->where('day', $yesterday->format('Y-m-d'))->count())->toBe(1)
        ->and(DB::table('llm_cost_daily')->where('day', $today->format('Y-m-d'))->count())->toBe(1);

    // 4. Расписание в routes/console.php: daily llm:cost:rollup-daily --days=2.
    $scheduled = collect(app(Schedule::class)->events())->first(
        static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'llm:cost:rollup-daily --days=2'),
    );
    expect($scheduled)->not->toBeNull()
        ->and($scheduled->expression)->toBe('0 0 * * *');

    // 5. Чистый откат down() удаляет только llm_cost_daily; llm_provider_calls и его записи не затрагиваются.
    $callsBeforeRollback = DB::table('llm_provider_calls')->count();
    $migrationFiles = glob(database_path('migrations/*_create_llm_cost_daily*.php'));
    expect($migrationFiles)->toHaveCount(1);

    $migration = require $migrationFiles[0];
    $migration->down();
    expect(Schema::hasTable('llm_cost_daily'))->toBeFalse()
        ->and(Schema::hasTable('llm_provider_calls'))->toBeTrue()
        ->and(DB::table('llm_provider_calls')->count())->toBe($callsBeforeRollback);

    $migration->up();
    expect(Schema::hasTable('llm_cost_daily'))->toBeTrue();
});
