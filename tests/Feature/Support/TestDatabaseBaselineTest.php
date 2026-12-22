<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;
use Tests\Support\Postgres\TestDatabaseBaseline;

/** Leaves the RefreshDatabase wrapper like the committing process-core tests do. */
function commitOutsideTestTransaction(): void
{
    while (DB::transactionLevel() > 0) {
        DB::rollBack();
    }
}

test('baseline возвращает committed данные, seeded строки и sequences к состоянию после миграций', function () {
    commitOutsideTestTransaction();
    // Earlier tests can advance a sequence without leaving rows (rolled-back inserts), so the
    // reference state is the baseline itself, not whatever this worker happened to have.
    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeTrue();
    $positions = static fn (): array => DB::table('pg_sequences')->where('schemaname', 'public')
        ->orderBy('sequencename')->pluck('last_value', 'sequencename')->all();
    $before = $positions();
    expect(count($before))->toBeGreaterThan(1);
    DB::select("SELECT nextval(format('%I.%I', schemaname, sequencename)::regclass) FROM pg_sequences WHERE schemaname = 'public'");
    expect($positions())->not->toBe($before);

    $settings = DB::table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all();
    $sequence = $before['prc_settings_id_seq'];

    DB::table('cache')->insert(['key' => 'baseline-probe', 'value' => 'committed', 'expiration' => 1]);
    DB::table('prc_settings')->where('id', $settings[0]['id'])->delete();
    DB::table('prc_settings')->where('id', $settings[1]['id'])->update(['payload' => '"changed"']);
    DB::table('prc_settings')->insert(['group' => 'baseline', 'name' => 'probe', 'locked' => false, 'payload' => '1']);

    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeTrue()
        ->and($positions())->toBe($before)
        ->and(DB::table('cache')->count())->toBe(0)
        ->and(DB::table('prc_settings')->orderBy('id')->get()->map(fn (object $row): array => (array) $row)->all())->toBe($settings)
        ->and(DB::table('pg_sequences')->where('schemaname', 'public')->where('sequencename', 'prc_settings_id_seq')->value('last_value'))->toBe($sequence);

    DB::beginTransaction();
});

test('baseline отказывается восстанавливать схему с committed DDL, и следующий тест получает migrate:fresh', function () {
    commitOutsideTestTransaction();
    DB::statement('CREATE TABLE baseline_drift_probe (id bigint PRIMARY KEY)');

    try {
        expect(TestDatabaseBaseline::restore(DB::connection()))->toBeFalse();
    } finally {
        DB::statement('DROP TABLE baseline_drift_probe');
    }
});

test('после отказа baseline следующий тест работает на свежей схеме без drift-таблицы', function () {
    expect(DB::getSchemaBuilder()->hasTable('baseline_drift_probe'))->toBeFalse()
        ->and(DB::table('prc_settings')->count())->toBeGreaterThan(0);
});

test('isPristine замечает строки, записанные без закрытия обёртки, и изменение seeded строк', function () {
    $row = DB::table('prc_settings')->orderBy('id')->first();
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeTrue();

    DB::table('cache')->insert(['key' => 'pristine-probe', 'value' => 'inside wrapper', 'expiration' => 1]);
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeFalse();

    DB::table('cache')->delete();
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeTrue();

    DB::table('prc_settings')->where('id', $row->id)->update(['payload' => '"changed"']);
    expect(TestDatabaseBaseline::isPristine(DB::connection()))->toBeFalse();
});

test('baseline замечает изменение ordinal_position при пересоздании последней колонки', function () {
    commitOutsideTestTransaction();
    DB::statement('ALTER TABLE llm_async_operations DROP COLUMN webhook_event_ids');
    DB::statement("ALTER TABLE llm_async_operations ADD COLUMN webhook_event_ids jsonb NOT NULL DEFAULT '[]'::jsonb");

    expect(TestDatabaseBaseline::restore(DB::connection()))->toBeFalse();
});
